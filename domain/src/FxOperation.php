<?php

declare(strict_types=1);

namespace SquadFX;

use const PHP_INT_MAX;

use DomainException;

/**
 * Agregado FxOperation — a fronteira de consistência da operação de câmbio.
 *
 *   comando → valida invariantes → grava fato(s) → apply() dobra no estado.
 *
 * apply() é a única mutação e a MESMA usada para reconstituir do log.
 *
 * Regras de negócio impostas aqui:
 *   - Cotação = câmbio + spread + IOF (imposto), válida por uma janela (TTL).
 *   - Depósito fora da janela → deposit.expired → operation.cancelled.
 *   - Dois trilhos: FIAT (PIX/BRL, com IOF) e CRYPTO (stablecoin on-chain, pula conversão).
 *   - Limites min/máx por operação.
 */
final class FxOperation
{
    public const CHANNEL_FIAT = 'FIAT';
    public const CHANNEL_CRYPTO = 'CRYPTO';
    public const QUOTE_TTL_SECONDS = 900; // 15 min
    public const IOF_BPS = 38;            // 0,38% — imposto sobre operação de câmbio (FIAT)

    private string $id;
    private State $state;
    private int $version = 0;

    /** @var list<Event> */
    private array $uncommitted = [];

    private string $channel = self::CHANNEL_FIAT;
    private Currency $entryCurrency = Currency::BRL;
    private Money $gross;   // valor de entrada
    private Money $fee;     // spread
    private Money $iof;     // imposto (IOF), na moeda de entrada
    private Money $net;     // líquido a mover = gross − spread − IOF
    private float $quotedRate;
    private string $beneficiary = 'Beneficiário Intl.';
    private int $expiresAt = 0; // epoch; 0 = sem janela (usado em testes determinísticos)
    private ?Money $usdcOut = null;
    private ?Money $usdOut = null;

    private function __construct() {}

    // ─────────────────────────── Comandos ───────────────────────────

    public static function quote(string $id, int $grossMinor, float $rate, int $feeBps, string $beneficiary = 'Beneficiário Intl.', string $channel = self::CHANNEL_FIAT, int $createdAtEpoch = 0): self
    {
        $channel = mb_strtoupper($channel) === self::CHANNEL_CRYPTO ? self::CHANNEL_CRYPTO : self::CHANNEL_FIAT;
        $entry = $channel === self::CHANNEL_CRYPTO ? Currency::USDC : Currency::BRL;

        if ($grossMinor <= 0) {
            throw new DomainException('Valor da cotação deve ser positivo.');
        }
        if ($rate <= 0) {
            throw new DomainException('Taxa de câmbio deve ser positiva.');
        }
        [$min, $max] = self::limitsFor($entry);
        if ($grossMinor < $min || $grossMinor > $max) {
            throw new DomainException(
                'Valor fora dos limites da operação ('.Money::of($min, $entry)->format()
                .' – '.Money::of($max, $entry)->format().').'
            );
        }

        $fee = intdiv($grossMinor * $feeBps, 10_000);
        $iofBps = $channel === self::CHANNEL_FIAT ? self::IOF_BPS : 0; // IOF só no câmbio BRL
        $iof = intdiv($grossMinor * $iofBps, 10_000);
        $net = $grossMinor - $fee - $iof;

        $op = new self();
        $op->id = $id;
        $op->recordThat('quote.created', [
            'gross' => $grossMinor,
            'fee' => $fee,
            'iof' => $iof,
            'net' => $net,
            'quoted_rate' => $rate,
            'fee_bps' => $feeBps,
            'iof_bps' => $iofBps,
            'beneficiary' => $beneficiary,
            'channel' => $channel,
            'entry_currency' => $entry->value,
            'quote_ttl_seconds' => self::QUOTE_TTL_SECONDS,
            'expires_at' => $createdAtEpoch > 0 ? $createdAtEpoch + self::QUOTE_TTL_SECONDS : 0,
        ]);

        return $op;
    }

    // ─────────────────────── Event sourcing plumbing ───────────────────────

    /** @param list<Event> $history */
    public static function reconstitute(string $id, array $history): self
    {
        $op = new self();
        $op->id = $id;
        foreach ($history as $event) {
            $op->apply($event);
        }

        return $op;
    }

    /**
     * Confirmação do depósito (webhook do banco / on-chain). Se chegar FORA da
     * janela de cotação, o depósito é rejeitado: deposit.expired → cancelada.
     */
    public function confirmDeposit(string $providerRef, int $amountMinor, int $nowEpoch = 0): void
    {
        $this->assertState(State::QUOTED);

        if ($this->expiresAt > 0 && $nowEpoch > 0 && $nowEpoch > $this->expiresAt) {
            $this->recordThat('deposit.expired', ['reason' => 'deposit_after_quote_window', 'received_at' => $nowEpoch]);
            $this->recordThat('operation.cancelled', ['reason' => 'deposit_window_expired']);

            return;
        }

        if ($amountMinor !== $this->gross->minor) {
            throw new DomainException('Depósito diverge do cotado.');
        }

        $this->recordThat('deposit.confirmed', [
            'provider_ref' => $providerRef,
            'amount' => $amountMinor,
            'currency' => $this->entryCurrency->value,
            'channel' => $this->channel,
        ]);
    }

    /** Expiração proativa da cotação (janela fechou sem depósito). */
    public function expireQuote(): void
    {
        $this->assertState(State::QUOTED);
        $this->recordThat('quote.expired', []);
        $this->recordThat('operation.cancelled', ['reason' => 'quote_window_expired']);
    }

    public function flagComplianceReview(string $reason): void
    {
        $this->assertState(State::DEPOSIT_CONFIRMED);
        $this->recordThat('compliance.review_required', ['reason' => $reason]);
    }

    public function approveCompliance(string $screeningRef): void
    {
        $this->assertState(State::DEPOSIT_CONFIRMED, State::IN_REVIEW);
        $this->recordThat('compliance.approved', ['screening_ref' => $screeningRef]);
    }

    public function rejectCompliance(string $reason): void
    {
        $this->assertState(State::DEPOSIT_CONFIRMED, State::IN_REVIEW);
        $this->recordThat('compliance.rejected', ['reason' => $reason]);
        $this->recordThat('refund.initiated', [
            'reason' => 'compliance_rejected',
            'amount' => $this->gross->minor,
            'currency' => $this->entryCurrency->value,
        ]);
    }

    public function executeConversion(float $executedRate, int $slippageToleranceBps): void
    {
        $this->assertState(State::COMPLIANCE_APPROVED);
        if ($this->channel !== self::CHANNEL_FIAT) {
            throw new DomainException('Conversão só no trilho FIAT — no CRYPTO os fundos já entram em stablecoin.');
        }
        if ($executedRate <= 0) {
            throw new DomainException('Taxa executada deve ser positiva.');
        }

        $usdcDecimal = ($this->net->minor / Currency::BRL->scale()) / $executedRate;
        $usdcOut = Money::fromDecimal($usdcDecimal, Currency::USDC);
        $slippageBps = (int) round(abs($executedRate - $this->quotedRate) / $this->quotedRate * 10_000);

        $this->recordThat('conversion.executed', [
            'executed_rate' => $executedRate,
            'net_brl' => $this->net->minor,
            'fee_brl' => $this->fee->minor,
            'iof_brl' => $this->iof->minor,
            'usdc_out' => $usdcOut->minor,
            'slippage_bps' => $slippageBps,
            'slippage_alert' => $slippageBps > $slippageToleranceBps,
        ]);
    }

    public function failConversion(string $reason): void
    {
        $this->assertState(State::COMPLIANCE_APPROVED);
        if ($this->channel !== self::CHANNEL_FIAT) {
            throw new DomainException('Falha de conversão só se aplica ao trilho FIAT.');
        }
        $this->recordThat('conversion.failed', ['reason' => $reason]);
        $this->recordThat('refund.initiated', [
            'reason' => 'conversion_failed',
            'amount' => $this->gross->minor,
            'currency' => $this->entryCurrency->value,
        ]);
    }

    public function completeSettlement(): void
    {
        $scaleGap = intdiv(Currency::USDC->scale(), Currency::USD->scale());

        if ($this->channel === self::CHANNEL_CRYPTO) {
            $this->assertState(State::COMPLIANCE_APPROVED);
            $usdcIn = $this->usdcOut->minor;
            $this->recordThat('settlement.completed', [
                'channel' => self::CHANNEL_CRYPTO,
                'gross_usdc' => $this->gross->minor,
                'fee_usdc' => $this->fee->minor,
                'net_usdc' => $this->net->minor,
                'usdc_in' => $usdcIn,
                'usd_out' => intdiv($usdcIn, $scaleGap),
            ]);

            return;
        }

        $this->assertState(State::CONVERTED);
        $this->recordThat('settlement.completed', [
            'channel' => self::CHANNEL_FIAT,
            'usdc_in' => $this->usdcOut->minor,
            'usd_out' => intdiv($this->usdcOut->minor, $scaleGap),
        ]);
    }

    public function completePayout(string $providerRef): void
    {
        $this->assertState(State::SETTLED);
        $this->recordThat('payout.completed', ['provider_ref' => $providerRef, 'usd' => $this->usdOut->minor]);
    }

    public function reconcile(): void
    {
        $this->assertState(State::PAID_OUT);
        $this->recordThat('operation.reconciled', []);
    }

    public function completeRefund(string $providerRef): void
    {
        $this->assertState(State::REFUNDING);
        $this->recordThat('refund.completed', [
            'provider_ref' => $providerRef,
            'amount' => $this->gross->minor,
            'currency' => $this->entryCurrency->value,
        ]);
    }

    // ─────────────────────────── Acessores ───────────────────────────

    public function id(): string
    {
        return $this->id;
    }

    public function state(): State
    {
        return $this->state;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function channel(): string
    {
        return $this->channel;
    }

    /**
     * @return array{channel:string, entryCurrency:string, gross:int, fee:int, iof:int,
     *     net:int, quotedRate:float, beneficiary:string, expiresAt:int,
     *     usdcOut:int|null, usdOut:int|null, quoteTtl:int}
     */
    public function snapshot(): array
    {
        return [
            'channel' => $this->channel,
            'entryCurrency' => $this->entryCurrency->value,
            'gross' => $this->gross->minor,
            'fee' => $this->fee->minor,
            'iof' => $this->iof->minor,
            'net' => $this->net->minor,
            'quotedRate' => $this->quotedRate,
            'beneficiary' => $this->beneficiary,
            'expiresAt' => $this->expiresAt,
            'usdcOut' => $this->usdcOut?->minor,
            'usdOut' => $this->usdOut?->minor,
            'quoteTtl' => self::QUOTE_TTL_SECONDS,
        ];
    }

    /** @return list<Event> */
    public function pullUncommittedEvents(): array
    {
        $events = $this->uncommitted;
        $this->uncommitted = [];

        return $events;
    }

    /** @return array{0:int,1:int} */
    private static function limitsFor(Currency $c): array
    {
        return match ($c) {
            Currency::BRL => [10_000, 5_000_000],
            Currency::USDC => [10_000_000, 200_000_000_000],
            default => [1, PHP_INT_MAX],
        };
    }

    /** @param array<string, mixed> $payload */
    private function recordThat(string $type, array $payload): void
    {
        $event = new Event($type, $this->id, $this->version + 1, $payload);
        $this->apply($event);
        $this->uncommitted[] = $event;
    }

    private function apply(Event $event): void
    {
        $this->version = $event->aggregateVersion;
        $p = $event->payload;

        switch ($event->type) {
            case 'quote.created':
                // Fronteira de deserialização: o payload vem do log (JSON) como
                // mixed; aqui ele volta a ganhar tipo. É o único ponto onde isso ocorre.
                $this->channel = (string) ($p['channel'] ?? self::CHANNEL_FIAT);
                $this->entryCurrency = Currency::from((string) ($p['entry_currency'] ?? 'BRL'));
                $this->gross = new Money((int) $p['gross'], $this->entryCurrency);
                $this->fee = new Money((int) $p['fee'], $this->entryCurrency);
                $this->iof = new Money((int) ($p['iof'] ?? 0), $this->entryCurrency);
                $this->net = new Money((int) $p['net'], $this->entryCurrency);
                $this->quotedRate = (float) $p['quoted_rate'];
                $this->beneficiary = (string) ($p['beneficiary'] ?? 'Beneficiário Intl.');
                $this->expiresAt = (int) ($p['expires_at'] ?? 0);
                $this->state = State::QUOTED;
                break;
            case 'deposit.confirmed':
                if ($this->channel === self::CHANNEL_CRYPTO) {
                    $this->usdcOut = new Money($this->net->minor, Currency::USDC);
                }
                $this->state = State::DEPOSIT_CONFIRMED;
                break;
            case 'deposit.expired':
            case 'quote.expired':
                break;
            case 'operation.cancelled':
                $this->state = State::CANCELLED;
                break;
            case 'compliance.review_required':
                $this->state = State::IN_REVIEW;
                break;
            case 'compliance.approved':
                $this->state = State::COMPLIANCE_APPROVED;
                break;
            case 'compliance.rejected':
                $this->state = State::FAILED;
                break;
            case 'conversion.executed':
                $this->usdcOut = new Money((int) $p['usdc_out'], Currency::USDC);
                $this->state = State::CONVERTED;
                break;
            case 'conversion.failed':
                $this->state = State::FAILED;
                break;
            case 'settlement.completed':
                $this->usdOut = new Money((int) $p['usd_out'], Currency::USD);
                $this->state = State::SETTLED;
                break;
            case 'payout.completed':
                $this->state = State::PAID_OUT;
                break;
            case 'operation.reconciled':
                $this->state = State::RECONCILED;
                break;
            case 'refund.initiated':
                $this->state = State::REFUNDING;
                break;
            case 'refund.completed':
                $this->state = State::REFUNDED;
                break;
        }
    }

    private function assertState(State ...$allowed): void
    {
        if (!in_array($this->state, $allowed, true)) {
            $expected = implode(' | ', array_map(static fn (State $s): string => $s->name, $allowed));
            throw new DomainException(
                "Transição inválida em {$this->id}: estado atual {$this->state->name}, esperado {$expected}."
            );
        }
    }
}
