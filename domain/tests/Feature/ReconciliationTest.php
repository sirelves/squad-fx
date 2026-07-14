<?php

declare(strict_types=1);

/**
 * Testes de feature contra o FxApp completo (event store + provedores + webhooks)
 * sobre SQLite :memory: — o MESMO código do sistema web, sem tocar em disco.
 */

/** @param  list<array<string,mixed>>  $findings */
function flagged(array $findings): array
{
    return array_values(array_filter($findings, static fn ($r) => !$r['ok']));
}

it('reconcilia limpo quando nada se perde (caminho feliz)', function () {
    $app = fxApp();
    $id = $app->createOperation(300_000, 5.0, 200, 'Co', 'FIAT');
    for ($i = 0; $i < 6; $i++) {
        $app->advance($id);
    }

    expect(flagged($app->reconcile()))->toBeEmpty();
});

it('isola a operação quebrada entre várias — reconciliação POR operação', function () {
    $app = fxApp();

    // operação que perde o evento de conversão
    $bad = $app->createOperation(490_000, 5.0, 200, 'Bad', 'FIAT');
    $app->advance($bad);   // deposit
    $app->advance($bad);   // compliance
    $app->injectLostEvent($bad);

    // operação sã, completa até o fim
    $good = $app->createOperation(300_000, 5.0, 200, 'Good', 'FIAT');
    for ($i = 0; $i < 6; $i++) {
        $app->advance($good);
    }

    $flagged = flagged($app->reconcile());
    $allPointToBad = array_reduce($flagged, static fn ($carry, $r) => $carry && $r['op'] === $bad, true);
    $goodReconciled = array_filter($app->reconcile(), static fn ($r) => $r['op'] === $good && $r['ok']);

    expect($flagged)->toHaveCount(2)                 // bank_brl + exchange_usdc
        ->and($allPointToBad)->toBeTrue()            // toda divergência é da op quebrada
        ->and($goodReconciled)->not->toBeEmpty();    // a op sã aparece conciliada
});

it('dedupe idempotente: o mesmo webhook 3x credita e avança uma vez só', function () {
    $app = fxApp();
    $id = $app->createOperation(300_000, 5.0, 200, 'Co', 'FIAT');

    $app->ingestWebhook('evt-1', 'bank', $id);
    $app->ingestWebhook('evt-1', 'bank', $id);
    $app->ingestWebhook('evt-1', 'bank', $id);

    expect($app->webhookStats())->toMatchArray(['delivered' => 3, 'processed' => 1]);
});
