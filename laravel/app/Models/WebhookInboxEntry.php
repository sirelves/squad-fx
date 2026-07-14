<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Entrada do inbox idempotente de webhooks. A chave é o `provider_event_id`;
 * reentregar o mesmo id é no-op (a corrida perde no INSERT único).
 *
 * @property string $provider_event_id
 * @property string $provider
 * @property \Illuminate\Support\Carbon $received_at
 */
class WebhookInboxEntry extends Model
{
    public $incrementing = false;

    public $timestamps = false;
    protected $table = 'webhook_inbox';

    protected $primaryKey = 'provider_event_id';

    protected $keyType = 'string';

    protected $fillable = ['provider_event_id', 'provider', 'received_at'];

    protected $casts = ['received_at' => 'datetime'];
}
