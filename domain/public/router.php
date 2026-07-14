<?php

declare(strict_types=1);

/**
 * Front controller do sistema web. Uso:
 *
 *   php -S 127.0.0.1:8000 public/router.php
 *
 * Serve os arquivos estáticos de public/ e roteia /api/* para o serviço de
 * aplicação (FxApp) sobre um SQLite durável em var/squadfx.sqlite.
 */

use SquadFX\ConcurrencyConflict;
use SquadFX\FxApp;
use SquadFX\ProviderStore;
use SquadFX\SqliteEventStore;
use SquadFX\WebhookLog;

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

// ── estático: deixa o servidor embutido servir arquivos existentes ──
if ($uri !== '/api' && !str_starts_with($uri, '/api/')) {
    $file = __DIR__.$uri;
    if ($uri !== '/' && is_file($file)) {
        return false; // servido as-is pelo php -S
    }
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__.'/index.html');

    return true;
}

// ── API ──
require __DIR__.'/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$dbPath = __DIR__.'/../var/squadfx.sqlite';
@mkdir(dirname($dbPath), 0777, true);
$pdo = new PDO('sqlite:'.$dbPath, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$app = new FxApp(new SqliteEventStore($pdo), new ProviderStore($pdo), new WebhookLog($pdo));

$method = $_SERVER['REQUEST_METHOD'];
$path = mb_rtrim(mb_substr($uri, 4), '/'); // remove o prefixo /api
$path = $path === '' ? '/' : $path;
$body = json_decode(file_get_contents('php://input') ?: 'null', true) ?? [];

/** @var array<int,array{0:string,1:string,2:callable}> $routes */
$routes = [
    ['GET', '#^/operations$#', fn () => $app->listOperations()],
    ['POST', '#^/operations$#', fn () => ['id' => $app->createOperation(
        (int) ($body['gross'] ?? $body['gross_brl'] ?? 0),
        (float) ($body['rate'] ?? 0),
        (int) ($body['fee_bps'] ?? 0),
        (string) ($body['beneficiary'] ?? 'Beneficiário Intl.'),
        (string) ($body['channel'] ?? 'FIAT'),
    )]],
    ['GET', '#^/operations/([\w-]+)$#', fn ($id) => $app->getOperation($id)],
    ['POST', '#^/operations/([\w-]+)/advance$#', fn ($id) => ok($app->advance($id))],
    ['POST', '#^/webhooks/([\w-]+)$#', fn ($provider) => $app->ingestWebhook(
        (string) ($body['event_id'] ?? ''),
        $provider,
        (string) ($body['op_id'] ?? ''),
    )],
    ['POST', '#^/operations/([\w-]+)/review$#', fn ($id) => ok($app->flagReview($id))],
    ['POST', '#^/operations/([\w-]+)/compliance/approve$#', fn ($id) => ok($app->approveCompliance($id))],
    ['POST', '#^/operations/([\w-]+)/compliance/reject$#', fn ($id) => ok($app->rejectCompliance($id))],
    ['POST', '#^/operations/([\w-]+)/expire$#', fn ($id) => ok($app->expireQuote($id))],
    ['POST', '#^/operations/([\w-]+)/fail-conversion$#', fn ($id) => ok($app->failConversion($id))],
    ['POST', '#^/operations/([\w-]+)/slippage$#', fn ($id) => ok($app->convertHighSlippage($id))],
    ['POST', '#^/operations/([\w-]+)/inject-lost-event$#', fn ($id) => ok($app->injectLostEvent($id))],
    ['GET', '#^/ledger$#', fn () => $app->globalLedger()],
    ['POST', '#^/reconcile$#', fn () => $app->reconcile()],
    ['GET', '#^/providers$#', fn () => $app->providerStatements()],
    ['GET', '#^/notifications$#', fn () => $app->notifications()],
    ['GET', '#^/webhook-stats$#', fn () => $app->webhookStats()],
    ['POST', '#^/reset$#', fn () => ok($app->reset())],
];

function ok($_ = null): array
{
    return ['ok' => true];
}

try {
    foreach ($routes as [$verb, $pattern, $handler]) {
        if ($verb !== $method) {
            continue;
        }
        if (preg_match($pattern, $path, $m)) {
            $args = array_slice($m, 1);
            echo json_encode($handler(...$args), JSON_UNESCAPED_UNICODE);

            return true;
        }
    }
    http_response_code(404);
    echo json_encode(['error' => 'Rota não encontrada: '.$method.' '.$path]);
} catch (ConcurrencyConflict $e) {
    http_response_code(409);
    echo json_encode(['error' => $e->getMessage()]);
} catch (DomainException $e) {
    http_response_code(422);
    echo json_encode(['error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(404);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}

return true;
