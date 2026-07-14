<?php

declare(strict_types=1);

namespace SquadFX;

/**
 * Um fato imutável que já aconteceu. Nome no passado, sempre.
 *
 * - aggregateVersion: posição do evento DENTRO do stream do agregado (1,2,3...).
 *   É o que dá concorrência otimística (dois writers na mesma operação colidem).
 * - sequence / occurredAt: preenchidos pelo event store no append (ordem global
 *   + carimbo). O agregado não conhece a ordem global; o store é a autoridade.
 *
 * Em produção isto é uma linha append-only numa tabela Postgres
 * (aggregate_id, version, type, payload jsonb, occurred_at), UNIQUE(aggregate_id, version).
 */
final readonly class Event
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $type,
        public string $aggregateId,
        public int $aggregateVersion,
        public array $payload = [],
        public ?int $sequence = null,
        public ?string $occurredAt = null,
    ) {}

    public function stamped(int $sequence, string $occurredAt): self
    {
        return new self(
            $this->type,
            $this->aggregateId,
            $this->aggregateVersion,
            $this->payload,
            $sequence,
            $occurredAt,
        );
    }
}
