// Teste do motor JS: prova os invariantes do núcleo (paridade com o PHP).
const SquadFX = require('../public/assets/engine.js');
const { Engine, formatMoney, CHANNEL } = SquadFX;

let failures = 0;
function assert(cond, msg) { console.log((cond ? '  ✓ ' : '  ✗ ') + msg); if (!cond) failures++; }

console.log('\n1) Caminho feliz FIAT — ledger fecha em zero nas 3 moedas');
{
  const e = new Engine();
  const id = e.createOperation(500000, 5.0, 200, 'ACME Corp (US)', CHANNEL.FIAT);
  for (let i = 0; i < 6; i++) e.advance(id);
  const op = e.getOperation(id);
  assert(op.state === 'RECONCILED', 'estado final RECONCILED');
  assert(op.events.length === 7, '7 eventos (' + op.events.length + ')');
  assert(op.events[0].type === 'quote.created' && op.events[3].type === 'conversion.executed', 'nomes de eventos no padrão da spec');
  const tb = op.trialBalance;
  assert(tb.BRL === 0 && tb.USDC === 0 && tb.USD === 0, 'balancete zera');
  assert(e.reconcile().every((r) => r.ok), 'reconciliação OK');
}

console.log('\n2) Trilho CRYPTO — pula conversão, entra em stablecoin, off-ramp direto');
{
  const e = new Engine();
  const id = e.createOperation(1000000000, 5.0, 200, 'Yamada K.K.', CHANNEL.CRYPTO); // 1.000 USDC
  for (let i = 0; i < 5; i++) e.advance(id);
  const op = e.getOperation(id);
  assert(op.state === 'RECONCILED', 'estado final RECONCILED');
  assert(op.events.length === 6, '6 eventos — sem conversão (' + op.events.length + ')');
  assert(!op.events.some((ev) => ev.type === 'conversion.executed'), 'nenhum conversion.executed no crypto');
  assert(op.trialBalance.USDC === 0 && op.trialBalance.USD === 0, 'balancete crypto zera');
  assert(e.reconcile().every((r) => r.ok), 'reconciliação crypto OK');
}

console.log('\n3) Webhook idempotente — mesmo event_id credita 1x');
{
  const e = new Engine();
  const id = e.createOperation(500000, 5.0, 200);
  const r1 = e.ingestWebhook('whk-abc', 'banco', id);
  const r2 = e.ingestWebhook('whk-abc', 'banco', id); // reentrega
  const r3 = e.ingestWebhook('whk-abc', 'banco', id); // reentrega
  assert(r1.duplicate === false, '1ª entrega processada');
  assert(r2.duplicate === true && r3.duplicate === true, 'reentregas viram no-op');
  const deposits = e.getOperation(id).events.filter((ev) => ev.type === 'deposit.confirmed');
  assert(deposits.length === 1, 'apenas 1 deposit.confirmed gravado');
}

console.log('\n4) Compliance reprova → saga de estorno zera os livros');
{
  const e = new Engine();
  const id = e.createOperation(500000, 5.0, 200);
  e.advance(id); e.rejectCompliance(id); e.advance(id);
  const op = e.getOperation(id);
  assert(op.state === 'REFUNDED', 'estado final REFUNDED');
  assert(op.trialBalance.BRL === 0, 'BRL zerado pós-estorno');
}

console.log('\n5) Transição inválida + limites + TTL de cotação');
{
  const e = new Engine();
  const id = e.createOperation(500000, 5.0, 200);
  let blocked = false;
  try { e._load_(id).executeConversion(5.0, 100); } catch (x) { blocked = x instanceof SquadFX.DomainError; }
  assert(blocked, 'converter sem depósito é bloqueado');

  let lim = false;
  try { e.createOperation(5000, 5.0, 200); } catch (x) { lim = x instanceof SquadFX.DomainError; }
  assert(lim, 'valor abaixo do limite mínimo é rejeitado');

  const q = e.createOperation(500000, 5.0, 200);
  e.expireQuote(q);
  assert(e.getOperation(q).state === 'CANCELLED', 'quote.expired → CANCELLED');
  assert(e.getOperation(q).events.some((ev) => ev.type === 'quote.expired'), 'evento quote.expired gravado');
}

console.log('\n6) Reconciliação pega o evento perdido (FIAT)');
{
  const e = new Engine();
  const id = e.createOperation(500000, 5.0, 200);
  e.advance(id); e.advance(id); e.injectLostEvent(id);
  const flagged = e.reconcile().filter((r) => !r.ok);
  assert(flagged.length === 2, flagged.length + ' divergência(s) (esperado 2)');
  assert(flagged.some((r) => r.account === 'exchange_usdc' && r.diff > 0), 'exchange_usdc: provedor > ledger');
  assert(flagged.every((r) => r.op === id), 'divergência marcada com a operação (' + id + ')');
}

console.log('\n6b) Reconciliação isola a operação quebrada entre várias');
{
  const e = new Engine();
  const bad = e.createOperation(500000, 5.0, 200);   // esta perde o evento
  e.advance(bad); e.advance(bad); e.injectLostEvent(bad);
  const good = e.createOperation(300000, 5.0, 200);   // esta segue feliz até o fim
  for (let i = 0; i < 6; i++) e.advance(good);
  const flagged = e.reconcile().filter((r) => !r.ok);
  assert(flagged.length === 2, flagged.length + ' divergência(s) no total (esperado 2)');
  assert(flagged.every((r) => r.op === bad), 'toda divergência aponta para a operação quebrada, não a sã');
  assert(e.reconcile().some((r) => r.op === good && r.ok), 'a operação sã aparece conciliada');
}

console.log('\n7) Slippage acima da tolerância dispara alerta');
{
  const e = new Engine();
  const id = e.createOperation(500000, 5.0, 200);
  e.advance(id); e.advance(id); // deposit + compliance
  e.convertHighSlippage(id);
  const conv = e.getOperation(id).events.find((ev) => ev.type === 'conversion.executed');
  assert(conv.payload.slippage_alert === true, 'slippage_alert = true (' + conv.payload.slippage_bps + ' bps)');
  assert(e.getOperation(id).trialBalance.BRL === 0, 'ledger íntegro mesmo com alerta');
  assert(e.listOperations().find((o) => o.id === id).slippageAlert === true, 'flag de slippage aparece na listagem');
}

console.log('\n8) IOF na cotação (câmbio + spread + imposto)');
{
  const e = new Engine();
  const id = e.createOperation(500000, 5.0, 200); // spread 2% = 10000, IOF 0.38% = 1900
  const q = e.getOperation(id).events[0].payload;
  assert(q.fee === 10000 && q.iof === 1900, 'quote: fee=' + q.fee + ' iof=' + q.iof);
  assert(q.net === 500000 - 10000 - 1900, 'net = gross − spread − IOF (' + q.net + ')');
  for (let i = 0; i < 6; i++) e.advance(id);
  const op = e.getOperation(id);
  const tax = op.ledger.find((l) => l.account === 'tax_payable_brl');
  assert(tax && tax.minor === -1900, 'IOF lançado em tax_payable_brl (' + (tax ? tax.minor : 'ausente') + ')');
  assert(op.trialBalance.BRL === 0, 'ledger fecha em zero mesmo com imposto');
}

console.log('\n9) Janela de cotação: depósito fora do prazo → deposit.expired');
{
  const FxOperation = SquadFX.FxOperation;
  const op = FxOperation.quote('op-x', 500000, 5.0, 200, 'X', 'FIAT', 1000); // criada em t=1000, expira t=1900
  op.pull();
  op.confirmDeposit('pix-late', 500000, 5000); // depósito em t=5000 > 1900
  assert(op.state === 'CANCELLED', 'estado CANCELLED após depósito tardio');
  assert(op.uncommitted.some((ev) => ev.type === 'deposit.expired'), 'evento deposit.expired gravado');
  const op2 = FxOperation.quote('op-y', 500000, 5.0, 200, 'Y', 'FIAT', 1000);
  op2.confirmDeposit('pix-ok', 500000, 1500); // t=1500 < 1900 → confirma
  assert(op2.state === 'DEPOSIT_CONFIRMED', 'depósito dentro da janela confirma normal');
}

console.log('\n10) Projeção de notificações + estatística de webhook');
{
  const e = new Engine();
  const a = e.createOperation(500000, 5.0, 200);
  for (let i = 0; i < 6; i++) e.advance(a);       // reconciliada
  const b = e.createOperation(90000, 5.0, 250);
  e.ingestWebhook('w1', 'banco', b);              // deposit (1 entrega)
  e.ingestWebhook('w1', 'banco', b);              // retry (duplicada)
  e.flagReview(b);
  const notes = e.notifications();
  assert(notes.some((n) => n.sev === 'success'), 'notificação de conciliação presente');
  assert(notes.some((n) => n.sev === 'warn'), 'notificação de revisão presente');
  const stats = e.webhookStats();
  assert(stats.delivered === 2 && stats.processed === 1, 'webhook: ' + stats.delivered + ' entregues, ' + stats.processed + ' processado (retry absorvido)');
}

console.log('\n11) Formatação de dinheiro');
{
  assert(formatMoney(500000, 'BRL') === 'R$ 5.000,00', 'BRL: ' + formatMoney(500000, 'BRL'));
  assert(formatMoney(97610, 'USD') === '$ 976.10', 'USD: ' + formatMoney(97610, 'USD'));
  assert(formatMoney(1000000000, 'USDC') === '1,000.000000 USDC', 'USDC: ' + formatMoney(1000000000, 'USDC'));
}

console.log('\n' + (failures === 0 ? '✅ Todos os invariantes passaram.' : '❌ ' + failures + ' falha(s).'));
process.exit(failures === 0 ? 0 : 1);
