<?php

declare(strict_types=1);

namespace SquadFX;

/**
 * Caixa de entrada idempotente de webhooks.
 *
 * Provedores (banco, exchange, compliance) reentregam o MESMO webhook — por
 * design (at-least-once) ou por retry após timeout. Processar duas vezes credita
 * duas vezes. A defesa é dedupe pela chave do provedor (provider_event_id), que
 * em produção é uma UNIQUE constraint no Postgres — a corrida perde no banco,
 * não na aplicação.
 *
 * Isto é a PRIMEIRA camada. A segunda é a própria state machine: um segundo
 * DepositConfirmed cai num guard de transição inválida. Cinto e suspensório.
 */
final class WebhookInbox
{
    /** @var array<string, true> chaves já processadas */
    private array $processed = [];

    /**
     * @param  callable():void  $handler
     * @return bool true se processou; false se era duplicata (no-op)
     */
    public function receive(string $providerEventId, callable $handler): bool
    {
        if (isset($this->processed[$providerEventId])) {
            return false;
        }

        $this->processed[$providerEventId] = true;
        $handler();

        return true;
    }
}
