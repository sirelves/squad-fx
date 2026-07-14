<?php

declare(strict_types=1);

namespace SquadFX;

use PDO;

/**
 * Inbox idempotente de webhooks, persistido em SQLite.
 *
 * Provedores reentregam o MESMO webhook (at-least-once, retries após timeout).
 * A defesa é dedupe pela chave do provedor: UNIQUE(provider_event_id). A corrida
 * perde no INSERT, não numa checagem de aplicação. register() devolve true só na
 * primeira vez; reentregas viram no-op.
 */
final class WebhookLog
{
    public function __construct(private PDO $pdo)
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS webhook_inbox (
                provider_event_id TEXT PRIMARY KEY,
                provider          TEXT NOT NULL,
                received_at       TEXT NOT NULL
            )'
        );
        // Toda entrega (inclusive reentregas) é registrada aqui — a diferença
        // entre deliveries e inbox é exatamente quantos retries foram absorvidos.
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS webhook_deliveries (
                seq               INTEGER PRIMARY KEY AUTOINCREMENT,
                provider_event_id TEXT NOT NULL,
                provider          TEXT NOT NULL,
                received_at       TEXT NOT NULL
            )'
        );
    }

    /** @return bool true se novo (deve processar); false se duplicata (ignorar) */
    public function register(string $providerEventId, string $provider): bool
    {
        $at = gmdate('Y-m-d\TH:i:s\Z');
        $this->pdo->prepare(
            'INSERT INTO webhook_deliveries (provider_event_id, provider, received_at)
             VALUES (:id, :p, :at)'
        )->execute([':id' => $providerEventId, ':p' => $provider, ':at' => $at]);

        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO webhook_inbox (provider_event_id, provider, received_at)
             VALUES (:id, :p, :at)'
        );
        $stmt->execute([':id' => $providerEventId, ':p' => $provider, ':at' => $at]);

        return $stmt->rowCount() === 1;
    }

    public function count(): int
    {
        return $this->countOf('SELECT COUNT(*) FROM webhook_inbox');
    }

    /** @return array{delivered:int, processed:int} */
    public function stats(): array
    {
        return [
            'delivered' => $this->countOf('SELECT COUNT(*) FROM webhook_deliveries'),
            'processed' => $this->count(),
        ];
    }

    public function reset(): void
    {
        $this->pdo->exec('DELETE FROM webhook_inbox');
        $this->pdo->exec('DELETE FROM webhook_deliveries');
    }

    private function countOf(string $sql): int
    {
        $stmt = $this->pdo->query($sql);

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }
}
