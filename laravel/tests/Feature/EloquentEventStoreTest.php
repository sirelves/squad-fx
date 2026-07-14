<?php

declare(strict_types=1);

use App\EventSourcing\EloquentEventStore;
use SquadFX\ConcurrencyConflict;
use SquadFX\Event;

it('persiste e reconstitui eventos preservando ordem e payload', function () {
    $store = app(EloquentEventStore::class);
    $store->append('op-x', 0, [new Event('quote.created', 'op-x', 1, ['gross' => 500_000])]);
    $store->append('op-x', 1, [new Event('deposit.confirmed', 'op-x', 2, ['amount' => 500_000])]);

    $stream = $store->streamFor('op-x');

    expect($stream)->toHaveCount(2)
        ->and($stream[0]->type)->toBe('quote.created')
        ->and($stream[0]->payload['gross'])->toBe(500_000)
        ->and($stream[1]->aggregateVersion)->toBe(2)
        ->and($store->versionOf('op-x'))->toBe(2);
});

it('barra escrita concorrente com ConcurrencyConflict (optimistic lock no banco)', function () {
    $store = app(EloquentEventStore::class);
    $store->append('op-y', 0, [new Event('quote.created', 'op-y', 1, [])]);

    // segundo writer ancorado na versão errada (0) → conflito
    $store->append('op-y', 0, [new Event('deposit.confirmed', 'op-y', 2, [])]);
})->throws(ConcurrencyConflict::class);
