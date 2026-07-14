<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Uma linha append-only do event store. Fonte da verdade da operação de câmbio;
 * saldos, extratos e dashboards são projeções derivadas deste log.
 *
 * @property int $seq
 * @property string $aggregate_id
 * @property int $version
 * @property string $type
 * @property array<string, mixed> $payload
 * @property \Illuminate\Support\Carbon $occurred_at
 */
class StoredEvent extends Model
{
    public $timestamps = false;
    protected $table = 'stored_events';

    protected $primaryKey = 'seq';

    protected $fillable = ['aggregate_id', 'version', 'type', 'payload', 'occurred_at'];

    protected $casts = [
        'seq' => 'integer',
        'version' => 'integer',
        'payload' => 'array',
        'occurred_at' => 'datetime',
    ];
}
