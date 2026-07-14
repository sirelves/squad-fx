<?php

declare(strict_types=1);

namespace SquadFX;

use const JSON_UNESCAPED_UNICODE;

use PDO;
use Throwable;

/**
 * Event store durável em SQLite (via PDO). Append-only, com concorrência
 * otimística garantida no banco por UNIQUE(aggregate_id, version) — a corrida
 * perde no INSERT, não numa checagem de aplicação.
 *
 * É a versão de produção do mesmo contrato usado em memória na demo de terminal.
 */
final class SqliteEventStore implements EventStoreInterface
{
    public function __construct(private PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS events (
                seq          INTEGER PRIMARY KEY AUTOINCREMENT,
                aggregate_id TEXT    NOT NULL,
                version      INTEGER NOT NULL,
                type         TEXT    NOT NULL,
                payload      TEXT    NOT NULL,
                occurred_at  TEXT    NOT NULL,
                UNIQUE (aggregate_id, version)
            )'
        );
    }

    public function append(string $aggregateId, int $expectedVersion, array $events): void
    {
        $this->pdo->beginTransaction();
        try {
            $current = $this->versionOf($aggregateId);
            if ($current !== $expectedVersion) {
                throw new ConcurrencyConflict(
                    "Conflito de concorrência em {$aggregateId}: esperado v{$expectedVersion}, store em v{$current}"
                );
            }

            $stmt = $this->pdo->prepare(
                'INSERT INTO events (aggregate_id, version, type, payload, occurred_at)
                 VALUES (:aid, :ver, :type, :payload, :at)'
            );

            foreach ($events as $event) {
                $stmt->execute([
                    ':aid' => $event->aggregateId,
                    ':ver' => $event->aggregateVersion,
                    ':type' => $event->type,
                    ':payload' => json_encode($event->payload, JSON_UNESCAPED_UNICODE),
                    ':at' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function versionOf(string $aggregateId): int
    {
        $stmt = $this->pdo->prepare('SELECT MAX(version) FROM events WHERE aggregate_id = :aid');
        $stmt->execute([':aid' => $aggregateId]);
        $max = $stmt->fetchColumn();

        return $max === false || $max === null ? 0 : (int) $max;
    }

    public function streamFor(string $aggregateId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM events WHERE aggregate_id = :aid ORDER BY seq');
        $stmt->execute([':aid' => $aggregateId]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function all(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM events ORDER BY seq');
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_values(array_map($this->hydrate(...), $rows));
    }

    public function truncate(): void
    {
        $this->pdo->exec('DELETE FROM events');
        $this->pdo->exec("DELETE FROM sqlite_sequence WHERE name = 'events'");
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Event
    {
        // Fronteira de deserialização do banco: valores voltam a ganhar tipo aqui.
        $payload = json_decode((string) ($row['payload']), true);

        return new Event(
            (string) ($row['type']),
            (string) ($row['aggregate_id']),
            (int) ($row['version']),
            is_array($payload) ? $payload : [],
            (int) ($row['seq']),
            (string) ($row['occurred_at']),
        );
    }
}
