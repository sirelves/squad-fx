<?php

declare(strict_types=1);

use SquadFX\FxOperation;
use SquadFX\State;

/** @param  list<SquadFX\Event>  $events */
function eventTypes(array $events): array
{
    return array_map(static fn ($e) => $e->type, $events);
}

it('percorre o caminho feliz FIAT até RECONCILED, com os eventos da spec', function () {
    $op = fiatOp();
    $op->confirmDeposit('pix-1', 500_000);
    $op->approveCompliance('scr-1');
    $op->executeConversion(5.02, 100);
    $op->completeSettlement();
    $op->completePayout('swift-1');
    $op->reconcile();

    expect($op->state())->toBe(State::RECONCILED)
        ->and(eventTypes($op->pullUncommittedEvents()))->toBe([
            'quote.created',
            'deposit.confirmed',
            'compliance.approved',
            'conversion.executed',
            'settlement.completed',
            'payout.completed',
            'operation.reconciled',
        ]);
});

it('proíbe pular etapas — conversão sem depósito', function () {
    fiatOp()->executeConversion(5.0, 100);
})->throws(DomainException::class);

it('rejeita um segundo depósito na mesma operação (2ª camada de idempotência)', function () {
    $op = fiatOp();
    $op->confirmDeposit('pix-1', 500_000);
    $op->confirmDeposit('pix-1', 500_000);
})->throws(DomainException::class);

it('recusa depósito que diverge do valor cotado', function () {
    fiatOp()->confirmDeposit('pix-1', 499_999);
})->throws(DomainException::class);

it('reprova compliance e caminha a saga de estorno', function () {
    $op = fiatOp();
    $op->confirmDeposit('pix-1', 500_000);
    $op->rejectCompliance('match OFAC');
    expect($op->state())->toBe(State::REFUNDING);

    $op->completeRefund('refund-1');
    expect($op->state())->toBe(State::REFUNDED);
});

it('sinaliza slippage acima da tolerância sem corromper o evento', function () {
    $op = fiatOp();
    $op->confirmDeposit('pix-1', 500_000);
    $op->approveCompliance('scr-1');
    $op->executeConversion(5.15, 100); // ~300 bps vs tolerância 100

    $events = $op->pullUncommittedEvents();
    $conv = array_values(array_filter($events, static fn ($e) => $e->type === 'conversion.executed'))[0];

    expect($conv->payload['slippage_alert'])->toBeTrue()
        ->and($conv->payload['slippage_bps'])->toBeGreaterThan(100);
});

it('cobra IOF de 0,38% na cotação FIAT', function () {
    $events = fiatOp('op-iof', 500_000)->pullUncommittedEvents();
    $quote = $events[0];

    expect($quote->type)->toBe('quote.created')
        ->and($quote->payload['iof'])->toBe(1_900)   // 500.000 * 0,0038
        ->and($quote->payload['net'])->toBe(500_000 - 10_000 - 1_900);
});

it('no trilho CRYPTO pula a conversão BRL e chega a RECONCILED', function () {
    $op = FxOperation::quote('op-crypto', 1_000_000_000, 5.0, 200, 'JP', FxOperation::CHANNEL_CRYPTO);
    $op->confirmDeposit('0x1', 1_000_000_000);
    $op->approveCompliance('scr');
    $op->completeSettlement();
    $op->completePayout('swift-jp');
    $op->reconcile();

    expect(eventTypes($op->pullUncommittedEvents()))->not->toContain('conversion.executed')
        ->and($op->state())->toBe(State::RECONCILED);
});

it('expira o depósito que chega fora da janela de cotação', function () {
    $t0 = 1_700_000_000;
    $op = FxOperation::quote('op-late', 500_000, 5.0, 200, 'Late', FxOperation::CHANNEL_FIAT, $t0);
    $op->confirmDeposit('pix', 500_000, $t0 + FxOperation::QUOTE_TTL_SECONDS + 60);

    expect($op->state())->toBe(State::CANCELLED)
        ->and(eventTypes($op->pullUncommittedEvents()))->toContain('deposit.expired');
});

it('confirma normalmente o depósito dentro da janela', function () {
    $t0 = 1_700_000_000;
    $op = FxOperation::quote('op-ontime', 500_000, 5.0, 200, 'OnTime', FxOperation::CHANNEL_FIAT, $t0);
    $op->confirmDeposit('pix', 500_000, $t0 + 300);

    expect($op->state())->toBe(State::DEPOSIT_CONFIRMED);
});
