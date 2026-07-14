<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inbox idempotente de webhooks. Provedores reentregam o MESMO evento
 * (at-least-once, retries após timeout). A defesa é dedupe por
 * UNIQUE(provider_event_id): a corrida perde no INSERT. `webhook_deliveries`
 * guarda TODA entrega — a diferença para o inbox é quantos retries foram absorvidos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_inbox', function (Blueprint $table): void {
            $table->string('provider_event_id')->primary();
            $table->string('provider');
            $table->timestampTz('received_at');
        });

        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->bigIncrements('seq');
            $table->string('provider_event_id')->index();
            $table->string('provider');
            $table->timestampTz('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_inbox');
    }
};
