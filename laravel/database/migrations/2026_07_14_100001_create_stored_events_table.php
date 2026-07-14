<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Event store append-only. A concorrência otimística é garantida NO BANCO pela
 * UNIQUE(aggregate_id, version) — dois writers na mesma operação colidem no
 * INSERT, não numa checagem de aplicação. O log nunca é alterado nem apagado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stored_events', function (Blueprint $table): void {
            $table->bigIncrements('seq');           // ordem global (sequence)
            $table->string('aggregate_id')->index();
            $table->unsignedInteger('version');
            $table->string('type');
            $table->jsonb('payload');
            $table->timestampTz('occurred_at');

            $table->unique(['aggregate_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stored_events');
    }
};
