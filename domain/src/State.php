<?php

declare(strict_types=1);

namespace SquadFX;

/**
 * Estados da operação de câmbio. O estado NÃO é gravado — é derivado da
 * dobra dos eventos (fold). Está aqui só para expressar as transições legais.
 */
enum State: string
{
    case QUOTED = 'QUOTED';                         // cotação criada, aguardando depósito
    case DEPOSIT_CONFIRMED = 'DEPOSIT_CONFIRMED';   // fundos confirmados (PIX/on-chain)
    case IN_REVIEW = 'IN_REVIEW';                   // compliance pediu revisão manual (pausado)
    case COMPLIANCE_APPROVED = 'COMPLIANCE_APPROVED';
    case CONVERTED = 'CONVERTED';                   // BRL -> stablecoin executado
    case SETTLED = 'SETTLED';                       // off-ramp stablecoin -> USD feito
    case PAID_OUT = 'PAID_OUT';                     // dólar creditado no destino
    case RECONCILED = 'RECONCILED';                 // ledger fechado e conciliado (terminal ✓)

    // ── ramos de compensação (saga) ──
    case REFUNDING = 'REFUNDING';                   // estorno iniciado
    case REFUNDED = 'REFUNDED';                     // estorno concluído (terminal)
    case CANCELLED = 'CANCELLED';                   // expirou antes de mover dinheiro (terminal)
    case FAILED = 'FAILED';                         // estado transitório antes do refund

    public function isTerminal(): bool
    {
        return match ($this) {
            self::RECONCILED, self::REFUNDED, self::CANCELLED => true,
            default => false,
        };
    }
}
