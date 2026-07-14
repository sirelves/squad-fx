<?php

declare(strict_types=1);

use SquadFX\Currency;
use SquadFX\EventStore;
use SquadFX\FxOperation;
use SquadFX\Ledger;
use SquadFX\OperationRepository;

/**
 * Monta um mundo (store + ledger projetado) e devolve os dois.
 *
 * @return array{0: EventStore, 1: Ledger, 2: OperationRepository}
 */
function world(): array
{
    $store = new EventStore();
    $ledger = new Ledger();
    $store->subscribe($ledger->project(...));

    return [$store, $ledger, new OperationRepository($store)];
}

it('fecha o balancete em zero no caminho feliz FIAT', function () {
    [, $ledger, $repo] = world();

    $repo->save(FxOperation::quote('op-1', 500_000, 5.0, 200, 'Co'));
    $op = $repo->load('op-1');
    $op->confirmDeposit('pix', 500_000);
    $op->approveCompliance('scr');
    $op->executeConversion(5.02, 100);
    $op->completeSettlement();
    $op->completePayout('swift');
    $op->reconcile();
    $repo->save($op);

    // não lança — cada moeda soma zero
    $ledger->assertTrialBalanceZero();
    foreach ($ledger->trialBalance() as $money) {
        expect($money->isZero())->toBeTrue();
    }
});

it('registra o IOF como passivo no ledger (tax_payable_brl)', function () {
    [, $ledger, $repo] = world();

    $repo->save(FxOperation::quote('op-2', 500_000, 5.0, 200, 'Co'));
    $op = $repo->load('op-2');
    $op->confirmDeposit('pix', 500_000);
    $op->approveCompliance('scr');
    $op->executeConversion(5.02, 100);
    $repo->save($op);

    expect($ledger->balance('tax_payable_brl', Currency::BRL)->minor)->toBe(-1_900);
});

it('fecha o balancete em zero no trilho CRYPTO', function () {
    [, $ledger, $repo] = world();

    $repo->save(FxOperation::quote('op-3', 1_000_000_000, 5.0, 200, 'JP', FxOperation::CHANNEL_CRYPTO));
    $op = $repo->load('op-3');
    $op->confirmDeposit('0x1', 1_000_000_000);
    $op->approveCompliance('scr');
    $op->completeSettlement();
    $op->completePayout('swift');
    $op->reconcile();
    $repo->save($op);

    $ledger->assertTrialBalanceZero();
    foreach ($ledger->trialBalance() as $money) {
        expect($money->isZero())->toBeTrue();
    }
});
