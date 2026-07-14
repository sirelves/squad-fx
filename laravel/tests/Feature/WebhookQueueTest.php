<?php

declare(strict_types=1);

use App\Jobs\ProcessProviderWebhook;
use App\Ledger\WebhookInbox;
use App\Services\FxService;
use Illuminate\Support\Facades\Queue;

it('joga o processamento do webhook na fila (não processa inline no request)', function () {
    Queue::fake();

    $id = $this->postJson('/api/operations', ['gross' => 300_000, 'rate' => 5.0, 'fee_bps' => 200])->json('id');

    $this->postJson("/api/operations/{$id}/webhooks", ['event_id' => 'evt-1', 'provider' => 'bank'])
        ->assertStatus(202)
        ->assertJsonPath('queued', true);

    Queue::assertPushed(ProcessProviderWebhook::class, fn ($job) => $job->operationId === $id);
});

it('o job confirma o depósito via banco e é idempotente por estado', function () {
    $id = app(FxService::class)->createOperation(300_000, 5.0, 200, 'Co', 'FIAT');

    // roda o job duas vezes com o MESMO event_id (reentrega do provedor)
    (new ProcessProviderWebhook($id, 'evt-1', 'bank'))->handle(app(WebhookInbox::class), app(FxService::class));
    (new ProcessProviderWebhook($id, 'evt-1', 'bank'))->handle(app(WebhookInbox::class), app(FxService::class));

    $this->getJson("/api/operations/{$id}")->assertJsonPath('state', 'DEPOSIT_CONFIRMED');

    // uma entrega processada, ainda que registrada mais de uma vez
    expect(app(WebhookInbox::class)->stats())->toMatchArray(['delivered' => 2, 'processed' => 1]);
});
