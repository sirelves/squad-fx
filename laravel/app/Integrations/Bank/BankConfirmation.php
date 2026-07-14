<?php

declare(strict_types=1);

namespace App\Integrations\Bank;

/**
 * Resultado da consulta ao provedor bancário sobre um PIX: pago? por quanto?
 * sob qual referência. Imutável — é um fato vindo de fora.
 */
final readonly class BankConfirmation
{
    public function __construct(
        public bool $paid,
        public int $amountMinor,
        public string $reference,
    ) {}
}
