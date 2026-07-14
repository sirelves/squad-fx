<?php

declare(strict_types=1);

namespace SquadFX;

/**
 * Event store append-only, em memória.
 *
 * Duas garantias que importam para dinheiro:
 *
 *  1. Concorrência otimística: append() exige a versão esperada do stream.
 *     Se dois processos leem a operação na v5 e ambos tentam gravar a v6,
 *     um vence e o outro toma ConcurrencyConflict — nunca sobrescrita cega.
 *
 *  2. Projeção síncrona: assim que um evento é gravado, os projetores
 *     (ledger, read models) recebem. Aqui é in-process; em produção seria
 *     o mesmo commit (transactional outbox) ou um consumidor do log.
 *
 * O log NUNCA é alterado ou apagado. Corrigir = novo evento compensatório.
 */
final class EventStore implements EventStoreInterface
{
    /** @var list<Event> log global, ordenado */
    private array $log = [];

    private int $sequence = 0;
    private int $tick = 0;

    /** @var list<callable(Event):void> */
    private array $projectors = [];

    public function subscribe(callable $projector): void
    {
        $this->projectors[] = $projector;
    }

    /**
     * @param  list<Event>  $events
     *
     * @throws ConcurrencyConflict
     */
    public function append(string $aggregateId, int $expectedVersion, array $events): void
    {
        $current = $this->versionOf($aggregateId);
        if ($current !== $expectedVersion) {
            throw new ConcurrencyConflict(
                "Conflito de concorrência em {$aggregateId}: esperado v{$expectedVersion}, store está em v{$current}"
            );
        }

        foreach ($events as $event) {
            $stamped = $event->stamped(++$this->sequence, $this->syntheticClock());
            $this->log[] = $stamped;

            foreach ($this->projectors as $projector) {
                $projector($stamped);
            }
        }
    }

    public function versionOf(string $aggregateId): int
    {
        $version = 0;
        foreach ($this->log as $event) {
            if ($event->aggregateId === $aggregateId) {
                $version = $event->aggregateVersion;
            }
        }

        return $version;
    }

    /** @return list<Event> */
    public function streamFor(string $aggregateId): array
    {
        return array_values(array_filter(
            $this->log,
            static fn (Event $e): bool => $e->aggregateId === $aggregateId,
        ));
    }

    /** @return list<Event> */
    public function all(): array
    {
        return $this->log;
    }

    /**
     * Relógio lógico determinístico: mesma execução produz sempre os mesmos
     * carimbos, o que mantém a saída da demo reproduzível. Em produção é now().
     */
    private function syntheticClock(): string
    {
        $base = 1_752_000_000; // época fixa arbitrária

        return gmdate('Y-m-d\TH:i:s\Z', $base + (++$this->tick) * 7);
    }
}
