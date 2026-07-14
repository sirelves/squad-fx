<?php

declare(strict_types=1);

namespace SquadFX;

use DomainException;
use RuntimeException;

/**
 * Serviço de aplicação: a fronteira entre a API HTTP e o domínio.
 *
 * Comandos carregam o agregado, aplicam a regra, persistem eventos e espelham o
 * efeito no mundo real dos provedores. Consultas dobram os eventos em projeções.
 * As respostas têm o MESMO formato JSON do motor JS — por isso o painel web é
 * idêntico rodando contra esta API ou contra o motor no navegador.
 */
final class FxApp
{
    private const RECONCILED_ACCOUNTS = [
        'bank_brl' => 'BRL',
        'wallet_usdc' => 'USDC',
        'exchange_usdc' => 'USDC',
        'liquidity_usd' => 'USD',
    ];

    private OperationRepository $repo;

    public function __construct(
        private EventStoreInterface $store,
        private ProviderStore $providers,
        private WebhookLog $webhooks,
    ) {
        $this->repo = new OperationRepository($store);
    }

    // ─────────────────────────── Comandos ───────────────────────────

    public function createOperation(int $grossMinor, float $rate, int $feeBps, string $beneficiary, string $channel = 'FIAT'): string
    {
        $id = $this->nextId();
        $op = FxOperation::quote($id, $grossMinor, $rate, $feeBps, $beneficiary, $channel, time());
        $this->persist($op);

        return $id;
    }

    /**
     * As confirmações dos provedores chegam por webhook idempotente. Reentregar
     * o mesmo provider_event_id é no-op — credita/avança exatamente uma vez.
     *
     * @return array{duplicate:bool}
     */
    public function ingestWebhook(string $providerEventId, string $provider, string $opId): array
    {
        if (!$this->webhooks->register($providerEventId, $provider)) {
            return ['duplicate' => true];
        }
        $this->advance($opId);

        return ['duplicate' => false];
    }

    /** Avança o caminho feliz simulando o próximo evento de provedor. */
    public function advance(string $id): void
    {
        $op = $this->repo->load($id);
        $snap = $op->snapshot();

        match ($op->state()) {
            State::QUOTED => $op->confirmDeposit($this->depositRef($snap['channel']), $snap['gross'], time()),
            State::DEPOSIT_CONFIRMED => $op->approveCompliance('scr-'.$this->ref()),
            State::IN_REVIEW => throw new DomainException('Operação em revisão manual — decida aprovar ou reprovar.'),
            State::COMPLIANCE_APPROVED => $snap['channel'] === 'CRYPTO'
                ? $op->completeSettlement()
                : $op->executeConversion(round($snap['quotedRate'] * 1.004, 2), 100),
            State::CONVERTED => $op->completeSettlement(),
            State::SETTLED => $op->completePayout('swift-'.$this->ref()),
            State::PAID_OUT => $op->reconcile(),
            State::REFUNDING => $op->completeRefund('refund-'.$this->ref()),
            default => throw new DomainException('Operação em estado terminal: '.$op->state()->name),
        };

        $this->persist($op);
    }

    /** Executa a conversão a uma taxa fora da tolerância → dispara slippage_alert. */
    public function convertHighSlippage(string $id): void
    {
        $op = $this->repo->load($id);
        $snap = $op->snapshot();
        if ($snap['channel'] !== 'FIAT') {
            throw new DomainException('Slippage só se aplica ao trilho FIAT (conversão na exchange).');
        }
        $op->executeConversion(round($snap['quotedRate'] * 1.03, 2), 100); // ~300 bps vs tolerância 100
        $this->persist($op);
    }

    public function flagReview(string $id): void
    {
        $op = $this->repo->load($id);
        $op->flagComplianceReview('match potencial em screening (PEP/sanções)');
        $this->persist($op);
    }

    public function approveCompliance(string $id): void
    {
        $op = $this->repo->load($id);
        $op->approveCompliance('scr-manual-'.$this->ref());
        $this->persist($op);
    }

    public function rejectCompliance(string $id): void
    {
        $op = $this->repo->load($id);
        $op->rejectCompliance('reprovado na revisão manual');
        $this->persist($op);
    }

    public function expireQuote(string $id): void
    {
        $op = $this->repo->load($id);
        $op->expireQuote();
        $this->persist($op);
    }

    public function failConversion(string $id): void
    {
        $op = $this->repo->load($id);
        $op->failConversion('exchange sem liquidez para o par');
        $this->persist($op);
    }

    /** Simula a exchange executando de verdade, mas o evento se perde (só FIAT). */
    public function injectLostEvent(string $id): void
    {
        $op = $this->repo->load($id);
        $snap = $op->snapshot();
        if ($op->state() !== State::COMPLIANCE_APPROVED || $snap['channel'] !== 'FIAT') {
            throw new DomainException('Só dá para "perder" a conversão a partir de COMPLIANCE_APPROVED no trilho FIAT.');
        }
        $execRate = round($snap['quotedRate'] * 1.004, 2);
        $usdcOut = (int) round(($snap['net'] / Currency::BRL->scale()) / $execRate * Currency::USDC->scale());

        $this->providers->credit('bank_brl', 'BRL', -$snap['net'], $id);
        $this->providers->credit('exchange_usdc', 'USDC', $usdcOut, $id);
    }

    public function reset(): void
    {
        if ($this->store instanceof SqliteEventStore) {
            $this->store->truncate();
        }
        $this->providers->reset();
        $this->webhooks->reset();
    }

    // ─────────────────────────── Consultas ───────────────────────────

    /** @return list<array<string,mixed>> */
    public function listOperations(): array
    {
        $out = [];
        foreach ($this->operationIds() as $id) {
            $stream = $this->store->streamFor($id);
            $op = FxOperation::reconstitute($id, $stream);
            $snap = $op->snapshot();
            $slippageAlert = false;
            foreach ($stream as $e) {
                if ($e->type === 'conversion.executed' && !empty($e->payload['slippage_alert'])) {
                    $slippageAlert = true;
                }
            }
            $out[] = [
                'id' => $id,
                'state' => $op->state()->value,
                'channel' => $snap['channel'],
                'gross' => $snap['gross'],
                'currency' => $snap['entryCurrency'],
                'beneficiary' => $snap['beneficiary'],
                'terminal' => $op->state()->isTerminal(),
                'events' => count($stream),
                'slippageAlert' => $slippageAlert,
                'updatedAt' => $stream === [] ? null : $stream[count($stream) - 1]->occurredAt,
            ];
        }

        return array_reverse($out);
    }

    /** @return array<string, mixed> */
    public function getOperation(string $id): array
    {
        $stream = $this->store->streamFor($id);
        if ($stream === []) {
            throw new RuntimeException('Operação não encontrada.');
        }
        $op = FxOperation::reconstitute($id, $stream);
        $snap = $op->snapshot();

        $ledger = new Ledger();
        $conversion = null;
        foreach ($stream as $e) {
            $ledger->project($e);
            if ($e->type === 'conversion.executed') {
                $conversion = $e->payload;
            }
        }

        return [
            'id' => $id,
            'state' => $op->state()->value,
            'terminal' => $op->state()->isTerminal(),
            'channel' => $snap['channel'],
            'entryCurrency' => $snap['entryCurrency'],
            'gross' => $snap['gross'],
            'fee' => $snap['fee'],
            'iof' => $snap['iof'],
            'net' => $snap['net'],
            'quotedRate' => $snap['quotedRate'],
            'expiresAt' => $snap['expiresAt'],
            'usdcOut' => $snap['usdcOut'],
            'usdOut' => $snap['usdOut'],
            'estimatedUsd' => $this->estimatedUsd($snap),
            'beneficiary' => $snap['beneficiary'],
            'conversion' => $conversion,
            'events' => array_map($this->serializeEvent(...), $stream),
            'ledger' => $this->serializeBalances($ledger),
            'trialBalance' => $this->serializeTrial($ledger),
        ];
    }

    /** @return array{balances: list<array{account:string, minor:int, currency:string}>, trialBalance: array<string,int>} */
    public function globalLedger(): array
    {
        $ledger = new Ledger();
        foreach ($this->store->all() as $e) {
            $ledger->project($e);
        }

        return ['balances' => $this->serializeBalances($ledger), 'trialBalance' => $this->serializeTrial($ledger)];
    }

    /**
     * Reconciliação OPERAÇÃO A OPERAÇÃO: para cada operação, cruza o ledger dela
     * (projeção do próprio stream) com o extrato real do provedor daquela operação.
     * Assim a divergência aponta QUAL operação ficou no limbo, não só a conta.
     *
     * @return list<array<string,mixed>>
     */
    public function reconcile(): array
    {
        $findings = [];
        foreach ($this->operationIds() as $id) {
            $ledger = new Ledger();
            foreach ($this->store->streamFor($id) as $e) {
                $ledger->project($e);
            }
            foreach (self::RECONCILED_ACCOUNTS as $account => $currency) {
                $book = $ledger->balance($account, Currency::from($currency))->minor;
                $real = $this->providers->balance($account, $id);
                // omite contas 100% zeradas dos dois lados (ruído).
                if ($book === 0 && $real === 0) {
                    continue;
                }
                $diff = $real - $book;
                $findings[] = [
                    'op' => $id,
                    'account' => $account,
                    'currency' => $currency,
                    'ledger' => $book,
                    'provider' => $real,
                    'diff' => $diff,
                    'ok' => $diff === 0,
                ];
            }
        }

        return $findings;
    }

    /** @return list<array{account:string, currency:string, minor:int}> */
    public function providerStatements(): array
    {
        return $this->providers->all();
    }

    /**
     * Projeção de notificações derivada dos eventos (read model).
     *
     * @return list<array<string, mixed>>
     */
    public function notifications(): array
    {
        $out = [];
        foreach ($this->store->all() as $e) {
            $n = $this->notificationFor($e);
            if ($n !== null) {
                $n['seq'] = $e->sequence;
                $n['at'] = $e->occurredAt;
                $out[] = $n;
            }
        }

        return array_reverse($out);
    }

    /** @return array<string, int> */
    public function webhookStats(): array
    {
        return $this->webhooks->stats();
    }

    /** @return array{sev:string, msg:string, op:string}|null */
    private function notificationFor(Event $e): ?array
    {
        $id = $e->aggregateId;
        $p = $e->payload;

        return match ($e->type) {
            'compliance.review_required' => ['sev' => 'warn', 'msg' => 'Revisão manual de compliance necessária', 'op' => $id],
            'compliance.rejected' => ['sev' => 'error', 'msg' => 'Compliance reprovou — estorno iniciado', 'op' => $id],
            'conversion.executed' => !empty($p['slippage_alert'])
                ? ['sev' => 'warn', 'msg' => 'Slippage de '.((int) ($p['slippage_bps'] ?? 0)).' bps acima da tolerância', 'op' => $id]
                : null,
            'conversion.failed' => ['sev' => 'error', 'msg' => 'Conversão falhou — estorno iniciado', 'op' => $id],
            'deposit.expired' => ['sev' => 'info', 'msg' => 'Depósito fora da janela — operação cancelada', 'op' => $id],
            'quote.expired' => ['sev' => 'info', 'msg' => 'Cotação expirada — operação cancelada', 'op' => $id],
            'refund.completed' => ['sev' => 'info', 'msg' => 'Estorno concluído', 'op' => $id],
            'operation.reconciled' => ['sev' => 'success', 'msg' => 'Operação conciliada e encerrada', 'op' => $id],
            default => null,
        };
    }

    // ─────────────────────────── internals ───────────────────────────

    private function persist(FxOperation $op): void
    {
        $new = $op->pullUncommittedEvents();
        if ($new === []) {
            return;
        }
        $expected = $op->version() - count($new);
        $this->store->append($op->id(), $expected, $new);
        foreach ($new as $e) {
            $this->providers->mirror($e);
        }
    }

    /** @param array{channel:string, net:int, quotedRate:float, usdOut:int|null} $snap */
    private function estimatedUsd(array $snap): int
    {
        if ($snap['usdOut'] !== null) {
            return $snap['usdOut'];
        }
        if ($snap['channel'] === 'CRYPTO') {
            return intdiv($snap['net'], intdiv(Currency::USDC->scale(), Currency::USD->scale()));
        }

        return (int) round($snap['net'] / $snap['quotedRate']); // BRL cents / rate = USD cents
    }

    /** @return array<string, mixed> */
    private function serializeEvent(Event $e): array
    {
        return [
            'seq' => $e->sequence,
            'type' => $e->type,
            'aggregate_id' => $e->aggregateId,
            'aggregate_version' => $e->aggregateVersion,
            'payload' => $e->payload,
            'occurred_at' => $e->occurredAt,
        ];
    }

    /** @return list<array{account:string, minor:int, currency:string}> */
    private function serializeBalances(Ledger $ledger): array
    {
        $out = [];
        foreach ($ledger->balances() as $account => $money) {
            $out[] = ['account' => $account, 'minor' => $money->minor, 'currency' => $money->currency->value];
        }

        return $out;
    }

    /** @return array<string,int> */
    private function serializeTrial(Ledger $ledger): array
    {
        $out = [];
        foreach ($ledger->trialBalance() as $code => $money) {
            $out[$code] = $money->minor;
        }

        return $out;
    }

    /**
     * Ids das operações, na ordem em que apareceram no log.
     *
     * @return list<string>
     */
    private function operationIds(): array
    {
        $ids = [];
        foreach ($this->store->all() as $e) {
            if (!in_array($e->aggregateId, $ids, true)) {
                $ids[] = $e->aggregateId;
            }
        }

        return $ids;
    }

    private function nextId(): string
    {
        $max = 1_000;
        foreach ($this->store->all() as $e) {
            if (preg_match('/^op-(\d+)$/', $e->aggregateId, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return 'op-'.($max + 1);
    }

    private function depositRef(string $channel): string
    {
        return ($channel === 'CRYPTO' ? '0x' : 'pix-').$this->ref();
    }

    private function ref(): string
    {
        return bin2hex(random_bytes(2));
    }
}
