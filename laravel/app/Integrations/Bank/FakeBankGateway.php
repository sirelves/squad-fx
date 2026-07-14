<?php

declare(strict_types=1);

namespace App\Integrations\Bank;

/**
 * Banco de mentira para dev/demo: confirma o valor esperado. Deixa o pipeline
 * inteiro rodar sem um provedor real — a mesma porta que, em produção, o
 * SaloonBankGateway preenche com HTTP de verdade.
 */
final class FakeBankGateway implements BankGateway
{
    public function confirmPix(string $operationId, int $expectedAmountMinor, string $currency): BankConfirmation
    {
        return new BankConfirmation(
            paid: true,
            amountMinor: $expectedAmountMinor,
            reference: 'pix-fake-'.mb_substr(md5($operationId), 0, 8),
        );
    }
}
