<?php

declare(strict_types=1);

namespace App\Integrations\Bank;

/**
 * Porta para o provedor bancário (BaaS). O domínio nunca fala HTTP direto:
 * depende desta abstração, e a infra escolhe a implementação (Saloon real em
 * produção, fake em dev/teste). Trocar de banco = trocar o binding, não o código.
 */
interface BankGateway
{
    /**
     * Confirma junto ao banco que o PIX daquela operação caiu — defesa contra
     * webhook forjado: não confiamos no aviso, verificamos na fonte.
     */
    public function confirmPix(string $operationId, int $expectedAmountMinor, string $currency): BankConfirmation;
}
