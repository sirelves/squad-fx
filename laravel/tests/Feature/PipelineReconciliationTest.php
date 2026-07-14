<?php

declare(strict_types=1);

/** Cria uma operação FIAT e devolve o id. */
function createFiat(Tests\TestCase $t, int $gross = 300_000): string
{
    return $t->postJson('/api/operations', ['gross' => $gross, 'rate' => 5.0, 'fee_bps' => 200])->json('id');
}

it('percorre o pipeline completo pela API até RECONCILED, fechando o ledger em zero', function () {
    $id = createFiat($this);

    // depósito entra pelo webhook (fila sync no teste → processa e confirma via banco fake)
    $this->postJson("/api/operations/{$id}/webhooks", ['event_id' => 'e-1'])->assertStatus(202);

    // compliance → conversão → liquidação → payout → reconciliação
    for ($i = 0; $i < 5; $i++) {
        $this->postJson("/api/operations/{$id}/advance")->assertOk();
    }

    $show = $this->getJson("/api/operations/{$id}")->assertOk();
    $show->assertJsonPath('state', 'RECONCILED');

    foreach ($show->json('trialBalance') as $minor) {
        expect($minor)->toBe(0); // cada moeda fecha em zero
    }
});

it('reconcilia POR operação: isola a operação quebrada entre várias', function () {
    // operação sã, completa
    $good = createFiat($this);
    $this->postJson("/api/operations/{$good}/webhooks", ['event_id' => 'g-1'])->assertStatus(202);
    for ($i = 0; $i < 5; $i++) {
        $this->postJson("/api/operations/{$good}/advance")->assertOk();
    }

    // operação que perde o evento de conversão
    $bad = createFiat($this, 490_000);
    $this->postJson("/api/operations/{$bad}/webhooks", ['event_id' => 'b-1'])->assertStatus(202);
    $this->postJson("/api/operations/{$bad}/advance")->assertOk(); // compliance approved
    $this->postJson("/api/operations/{$bad}/inject-lost-event")->assertOk();

    $findings = $this->postJson('/api/reconcile')->assertOk()->json();
    $flagged = array_values(array_filter($findings, fn ($r) => !$r['ok']));

    expect($flagged)->toHaveCount(2)                                           // bank_brl + exchange_usdc
        ->and(collect($flagged)->every(fn ($r) => $r['op'] === $bad))->toBeTrue()  // só a op quebrada
        ->and(collect($findings)->contains(fn ($r) => $r['op'] === $good && $r['ok']))->toBeTrue();
});
