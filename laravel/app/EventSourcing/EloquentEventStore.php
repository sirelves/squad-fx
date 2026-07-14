<?php

declare(strict_types=1);

namespace App\EventSourcing;

use App\Models\StoredEvent;
use Illuminate\Support\Facades\DB;
use SquadFX\ConcurrencyConflict;
use SquadFX\Event;
use SquadFX\EventStoreInterface;

/**
 * Implementação de produção do contrato `EventStoreInterface` do domínio, sobre
 * Postgres/Eloquent. O domínio (framework-agnóstico) não muda — só a borda.
 *
 * Concorrência otimística em duas camadas: a checagem de versão aqui + a
 * UNIQUE(aggregate_id, version) no banco, que é a garantia real sob corrida.
 */
final class EloquentEventStore implements EventStoreInterface
{
    /** @param  list<Event>  $events */
    public function append(string $aggregateId, int $expectedVersion, array $events): void
    {
        DB::transaction(function () use ($aggregateId, $expectedVersion, $events): void {
            $current = $this->versionOf($aggregateId);
            if ($current !== $expectedVersion) {
                throw new ConcurrencyConflict(
                    "Conflito de concorrência em {$aggregateId}: esperado v{$expectedVersion}, store em v{$current}"
                );
            }

            foreach ($events as $event) {
                StoredEvent::create([
                    'aggregate_id' => $event->aggregateId,
                    'version' => $event->aggregateVersion,
                    'type' => $event->type,
                    'payload' => $event->payload,
                    'occurred_at' => now(),
                ]);
            }
        });
    }

    public function versionOf(string $aggregateId): int
    {
        return (int) StoredEvent::query()->where('aggregate_id', $aggregateId)->max('version');
    }

    /** @return list<Event> */
    public function streamFor(string $aggregateId): array
    {
        return StoredEvent::query()
            ->where('aggregate_id', $aggregateId)
            ->orderBy('seq')
            ->get()
            ->map($this->hydrate(...))
            ->all();
    }

    /** @return list<Event> */
    public function all(): array
    {
        return StoredEvent::query()->orderBy('seq')->get()->map($this->hydrate(...))->all();
    }

    private function hydrate(StoredEvent $row): Event
    {
        return new Event(
            $row->type,
            $row->aggregate_id,
            $row->version,
            $row->payload,
            $row->seq,
            $row->occurred_at->format('Y-m-d\TH:i:s\Z'),
        );
    }
}
