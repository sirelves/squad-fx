<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Models\WebhookInboxEntry;
use Illuminate\Support\Facades\DB;

/**
 * Inbox idempotente de webhooks. `register()` grava toda entrega (para medir
 * retries absorvidos) e devolve `true` só na primeira vez que aquele
 * `provider_event_id` aparece — reentregas viram no-op.
 */
final class WebhookInbox
{
    public function register(string $providerEventId, string $provider): bool
    {
        DB::table('webhook_deliveries')->insert([
            'provider_event_id' => $providerEventId,
            'provider' => $provider,
            'received_at' => now(),
        ]);

        return WebhookInboxEntry::query()->firstOrCreate(
            ['provider_event_id' => $providerEventId],
            ['provider' => $provider, 'received_at' => now()],
        )->wasRecentlyCreated;
    }

    /** @return array{delivered:int, processed:int} */
    public function stats(): array
    {
        return [
            'delivered' => (int) DB::table('webhook_deliveries')->count(),
            'processed' => (int) WebhookInboxEntry::query()->count(),
        ];
    }
}
