<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Models\ProviderStatement;
use Illuminate\Support\Facades\DB;
use SquadFX\Event;

/**
 * Espelho persistido dos saldos reais dos provedores, por (conta, operação).
 *
 * O mapeamento evento → movimento de saldo é a "regra do mundo real" (quanto o
 * banco/exchange/liquidez de fato mexeu). Vive separado do ledger contábil de
 * dupla entrada (que é projeção do log) — é o par que a reconciliação cruza.
 */
final class ProviderStatementStore
{
    /** Aplica o efeito de um evento nos saldos reais, marcado pela operação. */
    public function mirror(Event $event): void
    {
        foreach ($this->effectsOf($event) as [$account, $currency, $delta]) {
            $this->credit($account, $currency, $delta, $event->aggregateId);
        }
    }

    /**
     * Acumula um efeito de forma atômica (upsert com soma). O `ON CONFLICT`
     * do Postgres garante idempotência sob concorrência sem SELECT-then-UPDATE.
     */
    public function credit(string $account, string $currency, int $delta, string $opId = ''): void
    {
        DB::statement(
            'INSERT INTO provider_statements (account, op_id, currency, minor) VALUES (?, ?, ?, ?)
             ON CONFLICT (account, op_id) DO UPDATE SET minor = provider_statements.minor + EXCLUDED.minor',
            [$account, $opId, $currency, $delta],
        );
    }

    public function balanceForOp(string $account, string $opId): int
    {
        return (int) ProviderStatement::query()
            ->where('account', $account)
            ->where('op_id', $opId)
            ->value('minor');
    }

    /** @return list<array{account:string, currency:string, minor:int}> saldo somado por conta */
    public function statements(): array
    {
        return ProviderStatement::query()
            ->selectRaw('account, currency, SUM(minor) AS minor')
            ->groupBy('account', 'currency')
            ->havingRaw('SUM(minor) <> 0')
            ->orderBy('account')
            ->get()
            ->map(fn (ProviderStatement $r): array => [
                'account' => $r->account,
                'currency' => $r->currency,
                'minor' => (int) $r->minor,
            ])
            ->all();
    }

    /**
     * Regra de movimento real por evento (espelha o domínio: quanto cada
     * provedor de fato mexe). Em produção viveria como serviço de domínio
     * compartilhado; aqui é o adaptador de infra do lado Laravel.
     *
     * @return list<array{0:string, 1:string, 2:int}>
     */
    private function effectsOf(Event $event): array
    {
        $p = $event->payload;
        $n = static fn (string $k): int => (int) ($p[$k] ?? 0);

        return match ($event->type) {
            'deposit.confirmed' => ($p['currency'] ?? 'BRL') === 'USDC'
                ? [['wallet_usdc', 'USDC', $n('amount')]]
                : [['bank_brl', 'BRL', $n('amount')]],
            'conversion.executed' => [
                ['bank_brl', 'BRL', -$n('net_brl')],
                ['exchange_usdc', 'USDC', $n('usdc_out')],
            ],
            'settlement.completed' => ($p['channel'] ?? 'FIAT') === 'CRYPTO'
                ? [['wallet_usdc', 'USDC', -$n('net_usdc')], ['liquidity_usd', 'USD', $n('usd_out')]]
                : [['exchange_usdc', 'USDC', -$n('usdc_in')], ['liquidity_usd', 'USD', $n('usd_out')]],
            'payout.completed' => [['liquidity_usd', 'USD', -$n('usd')]],
            'refund.completed' => ($p['currency'] ?? 'BRL') === 'USDC'
                ? [['wallet_usdc', 'USDC', -$n('amount')]]
                : [['bank_brl', 'BRL', -$n('amount')]],
            default => [],
        };
    }
}
