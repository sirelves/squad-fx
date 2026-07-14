<?php

declare(strict_types=1);

namespace App\Services;

use App\EventSourcing\EloquentEventStore;
use App\Exceptions\OperationNotFound;
use App\Integrations\Bank\BankGateway;
use App\Ledger\ProviderStatementStore;
use App\Models\StoredEvent;
use DomainException;
use Illuminate\Support\Str;
use SquadFX\Currency;
use SquadFX\FxOperation;
use SquadFX\Ledger;
use SquadFX\State;

/**
 * Serviço de aplicação: a fronteira entre o Laravel (HTTP/filas) e o domínio.
 * Carrega o agregado dobrando o log, aplica a regra, persiste os eventos novos
 * e espelha o efeito no extrato dos provedores. Consultas dobram o log em projeções.
 */
final class FxService
{
    private const RECONCILED_ACCOUNTS = [
        'bank_brl' => 'BRL',
        'wallet_usdc' => 'USDC',
        'exchange_usdc' => 'USDC',
        'liquidity_usd' => 'USD',
    ];

    public function __construct(
        private readonly EloquentEventStore $store,
        private readonly ProviderStatementStore $providers,
        private readonly BankGateway $bank,
    ) {}

    public function createOperation(int $grossMinor, float $rate, int $feeBps, string $beneficiary, string $channel = 'FIAT'): string
    {
        $id = 'op-'.Str::lower((string) Str::ulid());
        $op = FxOperation::quote($id, $grossMinor, $rate, $feeBps, $beneficiary, $channel, time());
        $this->persist($op);

        return $id;
    }

    /**
     * Confirma o depósito consultando o banco na fonte (Saloon) — não confiamos
     * no webhook, verificamos. É aqui que a integração externa entra no pipeline.
     */
    public function confirmDepositFromBank(string $id): void
    {
        $op = $this->load($id);
        if ($op->state() !== State::QUOTED) {
            return; // idempotência pelo ESTADO: reentrega/retry após já confirmado é no-op
        }
        $snap = $op->snapshot();

        $confirmation = $this->bank->confirmPix($id, $snap['gross'], $snap['entryCurrency']);
        if (!$confirmation->paid) {
            throw new DomainException("Banco não confirmou o pagamento da operação {$id}.");
        }

        $op->confirmDeposit($confirmation->reference, $confirmation->amountMinor, time());
        $this->persist($op);
    }

    /** Avança o próximo passo do caminho feliz (o depósito entra pelo webhook/banco). */
    public function advance(string $id): void
    {
        $op = $this->load($id);
        $snap = $op->snapshot();

        match ($op->state()) {
            State::QUOTED => throw new DomainException('Aguardando confirmação de depósito (webhook do banco).'),
            State::DEPOSIT_CONFIRMED => $op->approveCompliance('scr-'.Str::random(6)),
            State::IN_REVIEW => throw new DomainException('Operação em revisão manual — decida aprovar ou reprovar.'),
            State::COMPLIANCE_APPROVED => $snap['channel'] === 'CRYPTO'
                ? $op->completeSettlement()
                : $op->executeConversion(round($snap['quotedRate'] * 1.004, 2), 100),
            State::CONVERTED => $op->completeSettlement(),
            State::SETTLED => $op->completePayout('swift-'.Str::random(6)),
            State::PAID_OUT => $op->reconcile(),
            default => throw new DomainException('Operação em estado terminal: '.$op->state()->name),
        };

        $this->persist($op);
    }

    /** Simula a exchange executando de verdade, mas o evento se perde (só FIAT). */
    public function injectLostEvent(string $id): void
    {
        $op = $this->load($id);
        $snap = $op->snapshot();
        if ($op->state() !== State::COMPLIANCE_APPROVED || $snap['channel'] !== 'FIAT') {
            throw new DomainException('Só dá para "perder" a conversão a partir de COMPLIANCE_APPROVED no trilho FIAT.');
        }
        $execRate = round($snap['quotedRate'] * 1.004, 2);
        $usdcOut = (int) round(($snap['net'] / Currency::BRL->scale()) / $execRate * Currency::USDC->scale());

        $this->providers->credit('bank_brl', 'BRL', -$snap['net'], $id);
        $this->providers->credit('exchange_usdc', 'USDC', $usdcOut, $id);
    }

    /**
     * Reconciliação operação a operação: cruza o ledger de cada operação com o
     * extrato do provedor daquela operação. A divergência aponta QUAL operação
     * ficou no limbo, não só a conta.
     *
     * @return list<array<string, mixed>>
     */
    public function reconcile(): array
    {
        $findings = [];
        foreach ($this->operationIds() as $id) {
            $ledger = new Ledger();
            foreach ($this->store->streamFor($id) as $event) {
                $ledger->project($event);
            }
            foreach (self::RECONCILED_ACCOUNTS as $account => $currency) {
                $book = $ledger->balance($account, Currency::from($currency))->minor;
                $real = $this->providers->balanceForOp($account, $id);
                if ($book === 0 && $real === 0) {
                    continue;
                }
                $findings[] = [
                    'op' => $id,
                    'account' => $account,
                    'currency' => $currency,
                    'ledger' => $book,
                    'provider' => $real,
                    'diff' => $real - $book,
                    'ok' => $real - $book === 0,
                ];
            }
        }

        return $findings;
    }

    /** @return array<string, mixed> */
    public function getOperation(string $id): array
    {
        $stream = $this->store->streamFor($id);
        if ($stream === []) {
            throw new OperationNotFound("Operação {$id} não encontrada.");
        }
        $op = FxOperation::reconstitute($id, $stream);
        $snap = $op->snapshot();

        $ledger = new Ledger();
        foreach ($stream as $event) {
            $ledger->project($event);
        }

        return [
            'id' => $id,
            'state' => $op->state()->value,
            'terminal' => $op->state()->isTerminal(),
            'channel' => $snap['channel'],
            'gross' => $snap['gross'],
            'currency' => $snap['entryCurrency'],
            'beneficiary' => $snap['beneficiary'],
            'events' => array_map(static fn ($e): array => [
                'seq' => $e->sequence,
                'type' => $e->type,
                'version' => $e->aggregateVersion,
                'occurred_at' => $e->occurredAt,
            ], $stream),
            'trialBalance' => array_map(
                static fn ($m): int => $m->minor,
                $ledger->trialBalance(),
            ),
        ];
    }

    private function load(string $id): FxOperation
    {
        $stream = $this->store->streamFor($id);
        if ($stream === []) {
            throw new OperationNotFound("Operação {$id} não encontrada.");
        }

        return FxOperation::reconstitute($id, $stream);
    }

    private function persist(FxOperation $op): void
    {
        $new = $op->pullUncommittedEvents();
        if ($new === []) {
            return;
        }
        $expected = $op->version() - count($new);
        $this->store->append($op->id(), $expected, $new);
        foreach ($new as $event) {
            $this->providers->mirror($event);
        }
    }

    /** @return list<string> */
    private function operationIds(): array
    {
        return StoredEvent::query()
            ->select('aggregate_id')
            ->groupBy('aggregate_id')
            ->orderByRaw('MIN(seq)')
            ->pluck('aggregate_id')
            ->all();
    }
}
