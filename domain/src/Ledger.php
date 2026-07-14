<?php

declare(strict_types=1);

namespace SquadFX;

use LogicException;

/**
 * Ledger de partidas dobradas, construído como PROJEÇÃO do event store.
 *
 * O event store é a fonte da verdade; o ledger é derivado — apague-o, reprocesse
 * o log, e ele volta idêntico.
 *
 * Invariante inegociável: toda partida (lançamentos de UM evento) soma zero
 * DENTRO de cada moeda. Se não somar, o sistema aborta na hora.
 *
 * Cross-currency (BRL→USDC→USD, ou USDC→USD no crypto) usa contas "suspense"
 * como ponte; cada perna fecha em zero na sua própria moeda.
 */
final class Ledger
{
    /** @var list<array{seq:int, event:string, account:string, amount:Money}> */
    private array $rows = [];

    /** @var array<string, Money> */
    private array $balances = [];

    public function project(Event $event): void
    {
        $postings = $this->postingsFor($event);
        if ($postings === []) {
            return;
        }
        $this->assertBalanced($event->type, $postings);

        foreach ($postings as [$account, $money]) {
            $this->rows[] = ['seq' => $event->sequence ?? 0, 'event' => $event->type, 'account' => $account, 'amount' => $money];
            $current = $this->balances[$account] ?? Money::zero($money->currency);
            $this->balances[$account] = $current->plus($money);
        }
    }

    public function balance(string $account, Currency $currency): Money
    {
        return $this->balances[$account] ?? Money::zero($currency);
    }

    /** @return array<string, Money> */
    public function balances(): array
    {
        return array_filter($this->balances, static fn (Money $m): bool => !$m->isZero());
    }

    /** @return array<string, Money> */
    public function trialBalance(): array
    {
        $totals = [];
        foreach ($this->balances as $money) {
            $code = $money->currency->value;
            $totals[$code] = ($totals[$code] ?? Money::zero($money->currency))->plus($money);
        }

        return $totals;
    }

    public function assertTrialBalanceZero(): void
    {
        foreach ($this->trialBalance() as $code => $total) {
            if (!$total->isZero()) {
                throw new LogicException("Balancete não fecha em {$code}: {$total}. Ledger corrompido.");
            }
        }
    }

    /** @return list<array{seq:int, event:string, account:string, amount:Money}> */
    public function rows(): array
    {
        return $this->rows;
    }

    /** @return list<array{0:string, 1:Money}> */
    private function postingsFor(Event $event): array
    {
        $p = $event->payload;
        // Fronteira de deserialização: os valores do payload (JSON/mixed) voltam a int aqui.
        $n = static fn (string $k): int => (int) ($p[$k] ?? 0);
        $brl = static fn (int $m): Money => new Money($m, Currency::BRL);
        $usdc = static fn (int $m): Money => new Money($m, Currency::USDC);
        $usd = static fn (int $m): Money => new Money($m, Currency::USD);

        switch ($event->type) {
            case 'deposit.confirmed':
                // FIAT entra no banco (BRL); CRYPTO entra na carteira on-chain (USDC).
                if (($p['currency'] ?? 'BRL') === 'USDC') {
                    return [['wallet_usdc', $usdc($n('amount'))], ['customer_hold_usdc', $usdc(-$n('amount'))]];
                }

                return [['bank_brl', $brl($n('amount'))], ['customer_hold_brl', $brl(-$n('amount'))]];

            case 'conversion.executed': // só FIAT
                return [
                    ['customer_hold_brl', $brl($n('fee_brl'))],
                    ['fee_revenue_brl', $brl(-$n('fee_brl'))],
                    ['customer_hold_brl', $brl($n('iof_brl'))],
                    ['tax_payable_brl', $brl(-$n('iof_brl'))],
                    ['bank_brl', $brl(-$n('net_brl'))],
                    ['customer_hold_brl', $brl($n('net_brl'))],
                    ['exchange_usdc', $usdc($n('usdc_out'))],
                    ['conversion_suspense_usdc', $usdc(-$n('usdc_out'))],
                ];

            case 'settlement.completed':
                if (($p['channel'] ?? 'FIAT') === 'CRYPTO') {
                    // spread realizado aqui (não houve conversão) + off-ramp da carteira.
                    return [
                        ['customer_hold_usdc', $usdc($n('fee_usdc'))],
                        ['fee_revenue_usdc', $usdc(-$n('fee_usdc'))],
                        ['wallet_usdc', $usdc(-$n('net_usdc'))],
                        ['customer_hold_usdc', $usdc($n('net_usdc'))],
                        ['liquidity_usd', $usd($n('usd_out'))],
                        ['conversion_suspense_usd', $usd(-$n('usd_out'))],
                    ];
                }

                return [
                    ['exchange_usdc', $usdc(-$n('usdc_in'))],
                    ['liquidity_usdc', $usdc($n('usdc_in'))],
                    ['liquidity_usdc', $usdc(-$n('usdc_in'))],
                    ['conversion_suspense_usdc', $usdc($n('usdc_in'))],
                    ['liquidity_usd', $usd($n('usd_out'))],
                    ['conversion_suspense_usd', $usd(-$n('usd_out'))],
                ];

            case 'payout.completed':
                return [['liquidity_usd', $usd(-$n('usd'))], ['beneficiary_usd', $usd($n('usd'))]];

            case 'refund.completed':
                if (($p['currency'] ?? 'BRL') === 'USDC') {
                    return [['wallet_usdc', $usdc(-$n('amount'))], ['customer_hold_usdc', $usdc($n('amount'))]];
                }

                return [['bank_brl', $brl(-$n('amount'))], ['customer_hold_brl', $brl($n('amount'))]];

            default:
                return [];
        }
    }

    /** @param list<array{0:string, 1:Money}> $postings */
    private function assertBalanced(string $eventType, array $postings): void
    {
        $sums = [];
        foreach ($postings as [$account, $money]) {
            $code = $money->currency->value;
            $sums[$code] = ($sums[$code] ?? 0) + $money->minor;
        }
        foreach ($sums as $code => $sum) {
            if ($sum !== 0) {
                throw new LogicException("Partida desbalanceada em {$eventType} ({$code}): resíduo {$sum}.");
            }
        }
    }
}
