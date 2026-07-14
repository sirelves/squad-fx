<?php

declare(strict_types=1);

namespace App\Providers;

use App\Integrations\Bank\BankConnector;
use App\Integrations\Bank\BankGateway;
use App\Integrations\Bank\FakeBankGateway;
use App\Integrations\Bank\SaloonBankGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // A porta do banco é resolvida pela config: `fake` em dev/teste, `saloon`
        // (HTTP real com retry) em produção. Trocar de provedor = trocar o binding.
        $this->app->bind(BankGateway::class, function (): BankGateway {
            if (config('services.bank.driver') === 'saloon') {
                return new SaloonBankGateway(new BankConnector(config('services.bank.base_url')));
            }

            return new FakeBankGateway;
        });
    }

    public function boot(): void {}
}
