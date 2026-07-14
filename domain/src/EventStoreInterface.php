<?php

declare(strict_types=1);

namespace SquadFX;

/**
 * Contrato do event store. Permite trocar a implementação (memória para a demo
 * de terminal, SQLite para o sistema web) sem tocar no domínio.
 */
interface EventStoreInterface
{
    /** @param list<Event> $events */
    public function append(string $aggregateId, int $expectedVersion, array $events): void;

    public function versionOf(string $aggregateId): int;

    /** @return list<Event> */
    public function streamFor(string $aggregateId): array;

    /** @return list<Event> */
    public function all(): array;
}
