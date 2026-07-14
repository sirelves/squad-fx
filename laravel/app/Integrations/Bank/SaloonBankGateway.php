<?php

declare(strict_types=1);

namespace App\Integrations\Bank;

use App\Integrations\Bank\Requests\ConfirmPixRequest;

/**
 * Implementação de produção do BankGateway: fala HTTP com o provedor via Saloon
 * (com retry/backoff no conector). Traduz a resposta bruta no fato do domínio.
 */
final class SaloonBankGateway implements BankGateway
{
    public function __construct(private readonly BankConnector $connector) {}

    public function confirmPix(string $operationId, int $expectedAmountMinor, string $currency): BankConfirmation
    {
        $response = $this->connector->send(new ConfirmPixRequest($operationId));
        $data = $response->json();

        return new BankConfirmation(
            paid: (bool) ($data['paid'] ?? false),
            amountMinor: (int) ($data['amount_minor'] ?? 0),
            reference: (string) ($data['reference'] ?? ''),
        );
    }
}
