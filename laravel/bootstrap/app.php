<?php

declare(strict_types=1);

use App\Exceptions\OperationNotFound;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use SquadFX\ConcurrencyConflict;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {})
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // Erros do domínio → status HTTP semânticos.
        $exceptions->render(fn (OperationNotFound $e) => response()->json(['error' => $e->getMessage()], 404));
        $exceptions->render(fn (ConcurrencyConflict $e) => response()->json(['error' => $e->getMessage()], 409));
        $exceptions->render(fn (DomainException $e) => response()->json(['error' => $e->getMessage()], 422));
    })->create();
