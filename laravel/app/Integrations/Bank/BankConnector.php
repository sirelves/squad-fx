<?php

declare(strict_types=1);

namespace App\Integrations\Bank;

use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Connector;
use Saloon\Http\Request;

/**
 * Conector Saloon do provedor bancário. Resiliência de verdade: até 3 tentativas
 * com backoff exponencial, mas SÓ em falhas transitórias — timeout/conexão e 5xx.
 * Um 4xx (ex.: pagamento inexistente) é definitivo e não se repete.
 */
final class BankConnector extends Connector
{
    public ?int $tries = 3;

    public ?int $retryInterval = 200; // ms, base do backoff

    public ?bool $useExponentialBackoff = true;

    public function __construct(private readonly string $baseUrl) {}

    public function resolveBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function handleRetry(FatalRequestException|RequestException $exception, Request $request): bool
    {
        if ($exception instanceof FatalRequestException) {
            return true; // conexão recusada / timeout → vale tentar de novo
        }

        return $exception->getResponse()->status() >= 500; // 5xx repete, 4xx desiste
    }

    /** @return array<string, string> */
    protected function defaultHeaders(): array
    {
        return ['Accept' => 'application/json'];
    }

    /** @return array<string, mixed> */
    protected function defaultConfig(): array
    {
        return ['timeout' => 5, 'connect_timeout' => 3];
    }
}
