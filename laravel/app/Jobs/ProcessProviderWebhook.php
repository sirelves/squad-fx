<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Ledger\WebhookInbox;
use App\Services\FxService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Processa o webhook do provedor bancário (PIX caiu) de forma ASSÍNCRONA e
 * resiliente.
 *
 * Idempotência em camadas:
 *   - `WebhookInbox` registra toda entrega (mede retries absorvidos).
 *   - O trabalho em si é idempotente pelo ESTADO do agregado: `confirmDepositFromBank`
 *     só age se a operação ainda está QUOTED. Assim, reentrega do provedor E retry
 *     do job são seguros — nunca credita duas vezes.
 *
 * Resiliência: até 5 tentativas com backoff progressivo; timeout curto por
 * tentativa. Falha transitória do banco (5xx/timeout) é reabsorvida pela fila.
 */
final class ProcessProviderWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    public function __construct(
        public readonly string $operationId,
        public readonly string $providerEventId,
        public readonly string $provider,
    ) {}

    /**
     * Backoff progressivo entre tentativas (segundos).
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [2, 5, 10, 30];
    }

    public function handle(WebhookInbox $inbox, FxService $fx): void
    {
        $inbox->register($this->providerEventId, $this->provider);
        $fx->confirmDepositFromBank($this->operationId);
    }
}
