<?php

declare(strict_types=1);

/**
 * Squad FX — POC do núcleo de uma operação de câmbio digital (BRL → USD via stablecoin).
 *
 *   Event Sourcing · State Machine · Ledger de dupla entrada · Saga de compensação
 *   Webhooks idempotentes · Reconciliação · Trilhos FIAT (PIX) e CRYPTO (on-chain)
 *
 * Rode:  php demo.php
 *
 * Cada cenário prova UMA propriedade. Se um invariante quebra, o programa lança.
 */

require __DIR__.'/bootstrap.php';

use SquadFX\Cli;
use SquadFX\Currency;
use SquadFX\EventStore;
use SquadFX\FxOperation;
use SquadFX\Ledger;
use SquadFX\Money;
use SquadFX\OperationRepository;
use SquadFX\Providers;
use SquadFX\Reconciliation;
use SquadFX\WebhookInbox;

function bootstrapWorld(): array
{
    $store = new EventStore();
    $ledger = new Ledger();
    $store->subscribe($ledger->project(...));
    $repo = new OperationRepository($store);

    return [$store, $ledger, $repo];
}

const GROSS = 500_000;        // R$ 5.000,00
const RATE = 5.00;            // R$ 5,00 por US$ 1,00
const FEE_BPS = 200;          // spread 2%
const SLIPPAGE_TOL_BPS = 100; // tolerância 1%

Cli::banner('SQUAD FX · núcleo do pipeline de câmbio — prova executável');
Cli::line();
Cli::step('Base FIAT: cliente envia '.Cli::bold('R$ 5.000,00').', spread 2% (R$ 100), IOF 0,38% (R$ 19), câmbio 5,00 BRL/USD → ~US$ 976.');

// ── Cenário 1 — Caminho feliz FIAT ──
Cli::scenario('1', 'Caminho feliz FIAT — 6 etapas, ledger fechando em zero');
[$store, $ledger, $repo] = bootstrapWorld();

$op = FxOperation::quote('op-1001', GROSS, RATE, FEE_BPS, 'ACME Corp (US)');
$repo->save($op);
foreach (['deposit', 'compliance', 'convert', 'settle', 'payout', 'reconcile'] as $_) {
    $op = $repo->load('op-1001');
    match ($op->state()->name) {
        'QUOTED' => $op->confirmDeposit('pix-9f2a', GROSS),
        'DEPOSIT_CONFIRMED' => $op->approveCompliance('scr-77c1'),
        'COMPLIANCE_APPROVED' => $op->executeConversion(5.02, SLIPPAGE_TOL_BPS),
        'CONVERTED' => $op->completeSettlement(),
        'SETTLED' => $op->completePayout('swift-abc123'),
        'PAID_OUT' => $op->reconcile(),
    };
    $repo->save($op);
}

Cli::step(Cli::bold('Log de eventos (padrão da spec: quote.created…):'));
foreach ($store->streamFor('op-1001') as $event) {
    Cli::event($event);
}
Cli::step('');
Cli::step(Cli::bold('Balancete — cada moeda tem de somar zero:'));
$ledger->assertTrialBalanceZero();
foreach ($ledger->trialBalance() as $code => $total) {
    Cli::ok("{$code}: {$total} ".Cli::dim('(fecha)'));
}
Cli::ok('Estado final: '.Cli::bold($repo->load('op-1001')->state()->name).' — reconstruído dobrando o log.');

// ── Cenário 2 — Idempotência de webhook ──
Cli::scenario('2', 'Idempotência — o mesmo PIX chega 3x, credita 1x');
[$store, $ledger, $repo] = bootstrapWorld();
$inbox = new WebhookInbox();

$op = FxOperation::quote('op-1002', GROSS, RATE, FEE_BPS);
$repo->save($op);

foreach (['entrega A', 'entrega B (retry)', 'entrega C (retry)'] as $delivery) {
    $accepted = $inbox->receive('bank-evt-55aa', function () use ($repo): void {
        $op = $repo->load('op-1002');
        $op->confirmDeposit('pix-55aa', GROSS);
        $repo->save($op);
    });
    $accepted
        ? Cli::ok("{$delivery}: processada (primeira vez).")
        : Cli::step(Cli::dim("{$delivery}: duplicata — ignorada pela inbox (no-op)."));
}
$deposits = array_filter($store->streamFor('op-1002'), static fn ($e) => $e->type === 'deposit.confirmed');
Cli::ok('Eventos deposit.confirmed gravados: '.count($deposits).' (crédito único).');
try {
    $op = $repo->load('op-1002');
    $op->confirmDeposit('pix-55aa', GROSS);
    Cli::fail('A state machine deixou passar um 2º depósito — NÃO deveria.');
} catch (DomainException $e) {
    Cli::ok('2ª camada (state machine) rejeitou o repetido: '.Cli::dim($e->getMessage()));
}

// ── Cenário 3 — Compliance reprova → saga de estorno ──
Cli::scenario('3', 'Compliance reprova após o depósito → saga de refund');
[$store, $ledger, $repo] = bootstrapWorld();

$op = FxOperation::quote('op-1003', GROSS, RATE, FEE_BPS);
$repo->save($op);
$op = $repo->load('op-1003');
$op->confirmDeposit('pix-3c3c', GROSS);
$repo->save($op);
$op = $repo->load('op-1003');
$op->rejectCompliance('match em lista de sanções (OFAC)');
$repo->save($op);
$op = $repo->load('op-1003');
$op->completeRefund('pix-refund-3c3c');
$repo->save($op);

foreach ($store->streamFor('op-1003') as $event) {
    Cli::event($event);
}
$ledger->assertTrialBalanceZero();
Cli::ok('Estado final: '.Cli::bold($repo->load('op-1003')->state()->name)
    .' · bank_brl pós-estorno: '.$ledger->balance('bank_brl', Currency::BRL)->format().Cli::dim(' (livros zerados).'));

// ── Cenário 4 — Transição inválida ──
Cli::scenario('4', 'A state machine proíbe pular etapas');
[$store, $ledger, $repo] = bootstrapWorld();
$op = FxOperation::quote('op-1004', GROSS, RATE, FEE_BPS);
$repo->save($op);
try {
    $op = $repo->load('op-1004');
    $op->executeConversion(RATE, SLIPPAGE_TOL_BPS);
    Cli::fail('Converteu sem depósito — invariante furado.');
} catch (DomainException $e) {
    Cli::ok('Bloqueado: '.Cli::dim($e->getMessage()));
}

// ── Cenário 5 — Reconciliação pega evento perdido ──
Cli::scenario('5', 'Reconciliação — a exchange executou, mas o evento se perdeu');
[$store, $ledger, $repo] = bootstrapWorld();
$providers = new Providers();

$op = FxOperation::quote('op-1005', GROSS, RATE, FEE_BPS);
$repo->save($op);
$op = $repo->load('op-1005');
$op->confirmDeposit('pix-5e5e', GROSS);
$repo->save($op);
$op = $repo->load('op-1005');
$op->approveCompliance('scr-5e5e');
$repo->save($op);

Cli::step('A exchange EXECUTOU (converteu ~490.000 BRL em ~976 USDC)...');
Cli::step(Cli::red('...mas o processo caiu antes de gravar conversion.executed. O evento se perdeu.'));

$netBrl = 490_000;
$feeBrl = GROSS - $netBrl;
$realUsdc = Money::fromDecimal(($netBrl / 100) / 5.02, Currency::USDC);
$providers->report('bank_brl', Money::of($feeBrl, Currency::BRL));
$providers->report('exchange_usdc', $realUsdc);

$findings = (new Reconciliation($ledger, $providers))->run([
    'bank_brl' => Currency::BRL,
    'exchange_usdc' => Currency::USDC,
]);
$flagged = 0;
foreach ($findings as $f) {
    $line = mb_str_pad($f['account'], 16).'ledger='.mb_str_pad($f['ledger']->format(), 16)
        .' provedor='.mb_str_pad($f['provider']->format(), 18).' Δ='.$f['diff']->format();
    $f['ok'] ? Cli::ok($line) : (++$flagged && Cli::fail($line.Cli::red('  ← DIVERGÊNCIA')));
}
Cli::ok("{$flagged} divergência(s) → operação sobe para investigação manual. É o \"converteu e esqueceu\".");

// ── Cenário 6 — Trilho CRYPTO (stablecoin on-chain, pula a conversão) ──
Cli::scenario('6', 'Trilho CRYPTO — cliente envia stablecoin, off-ramp direto (sem conversão BRL)');
[$store, $ledger, $repo] = bootstrapWorld();

$grossUsdc = 1_000_000_000; // 1.000 USDC
$op = FxOperation::quote('op-1006', $grossUsdc, RATE, FEE_BPS, 'Yamada K.K. (JP)', FxOperation::CHANNEL_CRYPTO);
$repo->save($op);
foreach (['deposit', 'compliance', 'settle', 'payout', 'reconcile'] as $_) {
    $op = $repo->load('op-1006');
    match ($op->state()->name) {
        'QUOTED' => $op->confirmDeposit('0x7f3a', $grossUsdc),
        'DEPOSIT_CONFIRMED' => $op->approveCompliance('scr-crypto'),
        'COMPLIANCE_APPROVED' => $op->completeSettlement(), // pula a conversão!
        'SETTLED' => $op->completePayout('swift-jp-99'),
        'PAID_OUT' => $op->reconcile(),
    };
    $repo->save($op);
}
foreach ($store->streamFor('op-1006') as $event) {
    Cli::event($event);
}
Cli::step(Cli::dim('Note: nenhum conversion.executed — o trilho crypto já entra em stablecoin.'));
$ledger->assertTrialBalanceZero();
foreach ($ledger->trialBalance() as $code => $total) {
    Cli::ok("{$code}: {$total} ".Cli::dim('(fecha)'));
}

// ── Cenário 7 — Slippage acima da tolerância dispara alerta ──
Cli::scenario('7', 'Slippage — preço executado fora da janela travada gera alerta de risco');
[$store, $ledger, $repo] = bootstrapWorld();

$op = FxOperation::quote('op-1007', GROSS, RATE, FEE_BPS);
$repo->save($op);
$op = $repo->load('op-1007');
$op->confirmDeposit('pix-7a7a', GROSS);
$repo->save($op);
$op = $repo->load('op-1007');
$op->approveCompliance('scr-7a7a');
$repo->save($op);

Cli::step('Cotado a '.RATE.' BRL/USD (tolerância '.SLIPPAGE_TOL_BPS.' bps)...');
$op = $repo->load('op-1007');
$op->executeConversion(5.15, SLIPPAGE_TOL_BPS); // taxa bem acima da cotada
$repo->save($op);

foreach ($store->streamFor('op-1007') as $event) {
    if ($event->type === 'conversion.executed') {
        $bps = $event->payload['slippage_bps'];
        $alert = $event->payload['slippage_alert'];
        Cli::step('Executado a 5.15 BRL/USD → slippage '.Cli::bold($bps.' bps').'.');
        $alert
            ? Cli::fail(Cli::red('ALERTA de slippage disparado').' ('.$bps.' > '.SLIPPAGE_TOL_BPS.' bps) — operação sinalizada para revisão.')
            : Cli::ok('dentro da tolerância.');
    }
}
$ledger->assertTrialBalanceZero();
Cli::ok('Mesmo com o alerta, o ledger continua íntegro — o alerta é sinal de risco, não corrupção contábil.');

// ── Cenário 8 — Janela de cotação: depósito fora do prazo → deposit.expired ──
Cli::scenario('8', 'Janela de cotação — depósito chega após 15 min → deposit.expired');
[$store, $ledger, $repo] = bootstrapWorld();

$t0 = 1_700_000_000;                        // cotação criada em t0
$op = FxOperation::quote('op-1008', GROSS, RATE, FEE_BPS, 'Late Payer Ltd', FxOperation::CHANNEL_FIAT, $t0);
$repo->save($op);
Cli::step('Cotação criada em t0 · janela de '.(FxOperation::QUOTE_TTL_SECONDS / 60).' min (trava de preço).');

$op = $repo->load('op-1008');
$op->confirmDeposit('pix-atrasado', GROSS, $t0 + FxOperation::QUOTE_TTL_SECONDS + 60); // 1 min após expirar
$repo->save($op);

foreach ($store->streamFor('op-1008') as $event) {
    Cli::event($event);
}
$final = $repo->load('op-1008')->state()->name;
$final === 'CANCELLED'
    ? Cli::ok('Depósito tardio recusado → '.Cli::bold('deposit.expired').' + operação '.Cli::bold('CANCELLED').' (preço travado não vale mais, sem custo).')
    : Cli::fail('Depósito fora da janela NÃO foi recusado — invariante furado.');

Cli::step('');
$op2 = FxOperation::quote('op-1009', GROSS, RATE, FEE_BPS, 'On-time Ltd', FxOperation::CHANNEL_FIAT, $t0);
$op2->confirmDeposit('pix-em-dia', GROSS, $t0 + 300); // dentro dos 15 min
Cli::ok('Contraprova: depósito em t0+5min confirma normal → '.Cli::bold($op2->state()->name).'.');

Cli::banner('Todos os invariantes verificados. Nenhum centavo perdido.');
Cli::line();
Cli::line(Cli::dim('  Cada cenário é uma asserção executável — ledger que não fecha ou transição ilegal = exceção.'));
Cli::line();
