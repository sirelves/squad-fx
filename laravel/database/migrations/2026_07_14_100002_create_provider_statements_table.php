<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extrato "real" dos provedores (banco, exchange, liquidez), por (conta, operação).
 * Caminho de escrita SEPARADO do event store — é essa separação que dá sentido à
 * reconciliação: quando um evento se perde, este número e o ledger divergem, e a
 * chave composta permite apontar QUAL operação ficou no limbo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_statements', function (Blueprint $table): void {
            $table->string('account');
            $table->string('op_id')->default('');
            $table->string('currency', 8);
            $table->bigInteger('minor')->default(0);

            $table->primary(['account', 'op_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_statements');
    }
};
