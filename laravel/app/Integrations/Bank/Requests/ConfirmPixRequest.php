<?php

declare(strict_types=1);

namespace App\Integrations\Bank\Requests;

use Saloon\Enums\Method;
use Saloon\Http\Request;

/**
 * Consulta o status do PIX de uma operação no provedor bancário.
 * Resposta esperada: { "paid": bool, "amount_minor": int, "reference": string }.
 */
final class ConfirmPixRequest extends Request
{
    protected Method $method = Method::GET;

    public function __construct(private readonly string $operationId) {}

    public function resolveEndpoint(): string
    {
        return '/payments/'.$this->operationId.'/status';
    }
}
