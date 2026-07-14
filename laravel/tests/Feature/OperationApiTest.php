<?php

declare(strict_types=1);

use App\Models\StoredEvent;

it('cria uma operação e persiste quote.created no event store', function () {
    $response = $this->postJson('/api/operations', [
        'gross' => 500_000,
        'rate' => 5.0,
        'fee_bps' => 200,
        'beneficiary' => 'ACME Corp (US)',
        'channel' => 'FIAT',
    ]);

    $response->assertCreated()->assertJsonStructure(['id']);
    $id = $response->json('id');

    expect(StoredEvent::where('aggregate_id', $id)->where('type', 'quote.created')->exists())->toBeTrue();

    $this->getJson("/api/operations/{$id}")
        ->assertOk()
        ->assertJsonPath('state', 'QUOTED')
        ->assertJsonPath('gross', 500_000);
});

it('valida a entrada e rejeita payload inválido', function () {
    $this->postJson('/api/operations', ['gross' => 0, 'rate' => -1, 'fee_bps' => 200])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['gross', 'rate']);
});

it('devolve 404 para operação inexistente', function () {
    $this->getJson('/api/operations/op-nao-existe')->assertNotFound();
});
