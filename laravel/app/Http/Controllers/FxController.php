<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\ProcessProviderWebhook;
use App\Services\FxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Borda HTTP do pipeline de câmbio. Controllers finos: validam, chamam o serviço
 * de aplicação e serializam. Nenhuma regra de negócio vive aqui.
 */
final class FxController extends Controller
{
    public function __construct(private readonly FxService $fx) {}

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'gross' => ['required', 'integer', 'min:1'],
            'rate' => ['required', 'numeric', 'gt:0'],
            'fee_bps' => ['required', 'integer', 'min:0', 'max:10000'],
            'beneficiary' => ['sometimes', 'string', 'max:120'],
            'channel' => ['sometimes', 'in:FIAT,CRYPTO'],
        ]);

        $id = $this->fx->createOperation(
            $request->integer('gross'),
            $request->float('rate'),
            $request->integer('fee_bps'),
            (string) $request->string('beneficiary', 'Beneficiário Intl.'),
            (string) $request->string('channel', 'FIAT'),
        );

        return response()->json(['id' => $id], 201);
    }

    /** Recebe o webhook do provedor e joga o processamento na FILA (idempotente). */
    public function webhook(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'event_id' => ['sometimes', 'string', 'max:120'],
            'provider' => ['sometimes', 'string', 'max:40'],
        ]);

        $eventId = $request->filled('event_id') ? (string) $request->string('event_id') : Str::uuid()->toString();
        ProcessProviderWebhook::dispatch($id, $eventId, (string) $request->string('provider', 'bank'));

        return response()->json(['queued' => true, 'event_id' => $eventId], 202);
    }

    public function advance(string $id): JsonResponse
    {
        $this->fx->advance($id);

        return response()->json(['ok' => true]);
    }

    public function injectLostEvent(string $id): JsonResponse
    {
        $this->fx->injectLostEvent($id);

        return response()->json(['ok' => true]);
    }

    public function reconcile(): JsonResponse
    {
        return response()->json($this->fx->reconcile());
    }

    public function show(string $id): JsonResponse
    {
        return response()->json($this->fx->getOperation($id));
    }
}
