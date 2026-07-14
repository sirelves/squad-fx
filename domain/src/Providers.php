<?php

declare(strict_types=1);

namespace SquadFX;

/**
 * Espelho dos saldos "reais" reportados pelas APIs dos provedores externos
 * (banco, exchange, provedor de liquidez) — a fonte da verdade do MUNDO,
 * fora do nosso ledger.
 *
 * A reconciliação existe justamente porque estes números e o nosso ledger são
 * escritos por caminhos diferentes e podem divergir: um webhook perdido, um
 * evento não gravado, uma ordem que executou mas cujo ack não voltou.
 */
final class Providers
{
    /** @var array<string, Money> */
    private array $statements = [];

    public function report(string $account, Money $balance): void
    {
        $this->statements[$account] = $balance;
    }

    public function statement(string $account, Currency $currency): Money
    {
        return $this->statements[$account] ?? Money::zero($currency);
    }
}
