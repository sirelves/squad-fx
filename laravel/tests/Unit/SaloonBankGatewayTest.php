<?php

declare(strict_types=1);

use App\Integrations\Bank\BankConnector;
use App\Integrations\Bank\Requests\ConfirmPixRequest;
use App\Integrations\Bank\SaloonBankGateway;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

it('traduz a resposta do banco (Saloon) no fato do domínio', function () {
    $connector = new BankConnector('https://bank.test');
    $connector->withMockClient(new MockClient([
        ConfirmPixRequest::class => MockResponse::make([
            'paid' => true,
            'amount_minor' => 500_000,
            'reference' => 'pix-123',
        ], 200),
    ]));

    $confirmation = (new SaloonBankGateway($connector))->confirmPix('op-1', 500_000, 'BRL');

    expect($confirmation->paid)->toBeTrue()
        ->and($confirmation->amountMinor)->toBe(500_000)
        ->and($confirmation->reference)->toBe('pix-123');
});

it('o conector do banco está configurado para retry resiliente', function () {
    $connector = new BankConnector('https://bank.test');

    expect($connector->tries)->toBe(3)
        ->and($connector->useExponentialBackoff)->toBeTrue()
        ->and($connector->retryInterval)->toBe(200);
});
