<?php

declare(strict_types=1);

namespace SquadFX;

use PDO;

/**
 * Espelho persistido dos saldos "reais" dos provedores externos (banco, exchange,
 * carteira on-chain, liquidez). Vive num caminho de escrita SEPARADO do event
 * store — é essa separação que dá sentido à reconciliação: quando um evento se
 * perde, o mundo real (aqui) e os nossos livros (ledger) divergem.
 */
final class ProviderStore
{
    public function __construct(private PDO $pdo)
    {
        // Saldo real por (conta, operação): a chave composta permite reconciliar
        // operação a operação — apontar QUAL delas ficou no limbo, não só a conta.
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS provider_statements (
                account  TEXT NOT NULL,
                op_id    TEXT NOT NULL DEFAULT \'\',
                currency TEXT NOT NULL,
                minor    INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (account, op_id)
            )'
        );
    }

    /** Aplica o efeito de um evento nos saldos reais dos provedores. */
    public function mirror(Event $event): void
    {
        foreach ($this->effectsOf($event) as [$account, $currency, $delta]) {
            $this->credit($account, $currency, $delta, $event->aggregateId);
        }
    }

    /** Aplica um efeito bruto (usado para simular o "evento perdido" sem gravar evento). */
    public function credit(string $account, string $currency, int $delta, string $opId = ''): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO provider_statements (account, op_id, currency, minor) VALUES (:a, :o, :c, :m)
             ON CONFLICT(account, op_id) DO UPDATE SET minor = minor + :m2'
        );
        $stmt->execute([':a' => $account, ':o' => $opId, ':c' => $currency, ':m' => $delta, ':m2' => $delta]);
    }

    /** Saldo real de uma conta. Com $opId, restringe àquela operação; sem, soma todas. */
    public function balance(string $account, ?string $opId = null): int
    {
        if ($opId !== null) {
            $stmt = $this->pdo->prepare('SELECT minor FROM provider_statements WHERE account = :a AND op_id = :o');
            $stmt->execute([':a' => $account, ':o' => $opId]);
        } else {
            $stmt = $this->pdo->prepare('SELECT COALESCE(SUM(minor), 0) FROM provider_statements WHERE account = :a');
            $stmt->execute([':a' => $account]);
        }
        $v = $stmt->fetchColumn();

        return $v === false ? 0 : (int) $v;
    }

    /** @return list<array{account:string, currency:string, minor:int}> — somado por conta (todas as operações). */
    public function all(): array
    {
        $stmt = $this->pdo->query(
            'SELECT account, currency, SUM(minor) AS minor FROM provider_statements
             GROUP BY account, currency HAVING SUM(minor) != 0 ORDER BY account'
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_values(array_map(static fn (array $r): array => [
            'account' => (string) ($r['account']),
            'currency' => (string) ($r['currency']),
            'minor' => (int) ($r['minor']),
        ], $rows));
    }

    public function reset(): void
    {
        $this->pdo->exec('DELETE FROM provider_statements');
    }

    /** @return list<array{0:string,1:string,2:int}> */
    private function effectsOf(Event $event): array
    {
        $p = $event->payload;

        return match ($event->type) {
            'deposit.confirmed' => ($p['currency'] ?? 'BRL') === 'USDC'
                ? [['wallet_usdc', 'USDC', (int) $p['amount']]]
                : [['bank_brl', 'BRL', (int) $p['amount']]],
            'conversion.executed' => [['bank_brl', 'BRL', -(int) $p['net_brl']], ['exchange_usdc', 'USDC', (int) $p['usdc_out']]],
            'settlement.completed' => ($p['channel'] ?? 'FIAT') === 'CRYPTO'
                ? [['wallet_usdc', 'USDC', -(int) $p['net_usdc']], ['liquidity_usd', 'USD', (int) $p['usd_out']]]
                : [['exchange_usdc', 'USDC', -(int) $p['usdc_in']], ['liquidity_usd', 'USD', (int) $p['usd_out']]],
            'payout.completed' => [['liquidity_usd', 'USD', -(int) $p['usd']]],
            'refund.completed' => ($p['currency'] ?? 'BRL') === 'USDC'
                ? [['wallet_usdc', 'USDC', -(int) $p['amount']]]
                : [['bank_brl', 'BRL', -(int) $p['amount']]],
            default => [],
        };
    }
}
