<?php

declare(strict_types=1);

use SquadFX\FxApp;
use SquadFX\FxOperation;
use SquadFX\ProviderStore;
use SquadFX\SqliteEventStore;
use SquadFX\WebhookLog;

/*
 * Bootstrap do Pest. O domínio é puro — os testes de unidade rodam sem banco;
 * os de feature usam SQLite :memory: (mesmo código do sistema web, zero disco).
 */

/** Uma operação FIAT padrão para os testes de domínio. */
function fiatOp(string $id = 'op-test', int $gross = 500_000): FxOperation
{
    return FxOperation::quote($id, $gross, 5.0, 200, 'Test Co');
}

/** FxApp completo sobre SQLite em memória — banco isolado por teste. */
function fxApp(): FxApp
{
    $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    return new FxApp(new SqliteEventStore($pdo), new ProviderStore($pdo), new WebhookLog($pdo));
}
