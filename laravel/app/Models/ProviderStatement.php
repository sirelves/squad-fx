<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Saldo "real" de um provedor por (conta, operação). Escrito por caminho
 * separado do event store — a divergência entre este número e o ledger é o que
 * a reconciliação persegue.
 *
 * @property string $account
 * @property string $op_id
 * @property string $currency
 * @property int $minor
 */
class ProviderStatement extends Model
{
    public $incrementing = false;

    public $timestamps = false;
    protected $table = 'provider_statements';

    protected $fillable = ['account', 'op_id', 'currency', 'minor'];

    protected $casts = ['minor' => 'integer'];
}
