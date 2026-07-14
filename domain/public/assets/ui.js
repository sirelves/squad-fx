/**
 * Squad FX — Console de Operações (UI).
 * Vanilla JS, sem build. Fala só com a interface `backend` (Local ou Http).
 */
(function () {
  'use strict';

  var fmt = window.SquadFX.formatMoney;
  var CHANNEL = window.SquadFX.CHANNEL;
  var TTL = window.SquadFX.QUOTE_TTL_SECONDS;
  var IOF_BPS = window.SquadFX.IOF_BPS;

  var state = {
    backend: null, ops: [], selectedId: null, detail: null,
    recon: [], providers: [], global: null, notes: [], whk: null, auto: false,
    modal: false, modalChannel: 'FIAT', lastWebhook: null,
  };
  var autoTimer = null, tickTimer = null;

  function nowEpoch() { return Math.floor(Date.now() / 1000); }
  function fmtCountdown(secs) {
    if (secs <= 0) return 'expirada';
    var m = Math.floor(secs / 60), s = secs % 60;
    return m + ':' + String(s).padStart(2, '0');
  }

  var STATE_META = {
    QUOTED: ['amber', 'Cotada'], DEPOSIT_CONFIRMED: ['amber', 'Depósito confirmado'],
    IN_REVIEW: ['purple', 'Em revisão'], COMPLIANCE_APPROVED: ['purple', 'Compliance OK'],
    CONVERTED: ['teal', 'Convertida'], SETTLED: ['teal', 'Liquidada'], PAID_OUT: ['teal', 'Paga'],
    RECONCILED: ['green', 'Conciliada'], REFUNDING: ['red', 'Estornando'],
    REFUNDED: ['dim', 'Estornada'], CANCELLED: ['dim', 'Cancelada'], FAILED: ['red', 'Falhou'],
  };
  function pill(st) { var m = STATE_META[st] || ['dim', st]; return '<span class="pill ' + m[0] + '">' + m[1] + '</span>'; }

  var STEPS = [
    ['quote.created', 'Cotação'], ['deposit.confirmed', 'Depósito'], ['compliance.approved', 'Compliance'],
    ['conversion.executed', 'Conversão'], ['settlement.completed', 'Liquidação'],
    ['payout.completed', 'Payout'], ['operation.reconciled', 'Conciliação'],
  ];
  var HAPPY = ['QUOTED', 'DEPOSIT_CONFIRMED', 'COMPLIANCE_APPROVED', 'CONVERTED', 'SETTLED', 'PAID_OUT'];

  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function chanTag(ch) { return ch === 'CRYPTO' ? '<span class="pill teal" style="margin-left:8px">CRYPTO</span>' : '<span class="pill amber" style="margin-left:8px">FIAT</span>'; }

  // ─────────────────── data flow ───────────────────
  // Resiliente: a listagem é a fonte da verdade. Se a op selecionada sumiu
  // (ex.: banco resetado sob a aba aberta), deseleciona em silêncio — sem toast
  // assustador nem detalhe fantasma. Cada consulta falha isolada, não aborta o refresh.
  async function refresh() {
    try { state.ops = await state.backend.listOperations(); } catch (e) { state.ops = []; }
    if (state.selectedId && !state.ops.some(function (o) { return o.id === state.selectedId; })) { state.selectedId = null; state.detail = null; state.lastWebhook = null; }
    if (!state.selectedId && state.ops.length) state.selectedId = state.ops[0].id;
    if (state.selectedId) {
      try { state.detail = await state.backend.getOperation(state.selectedId); }
      catch (e) { state.detail = null; state.selectedId = null; }
    } else { state.detail = null; }
    try { state.recon = await state.backend.reconcile(); } catch (e) { state.recon = []; }
    try { state.providers = await state.backend.providerStatements(); } catch (e) { state.providers = []; }
    try { state.global = await state.backend.globalLedger(); } catch (e) { state.global = null; }
    try { state.notes = await state.backend.notifications(); } catch (e) { state.notes = []; }
    try { state.whk = await state.backend.webhookStats(); } catch (e) { state.whk = null; }
    render();
  }

  function call(promise, okMsg) {
    Promise.resolve(promise).then(function () { if (okMsg) toast(okMsg, 'ok'); return refresh(); })
      .catch(function (e) { toast(e.message, 'err'); refresh(); });
  }

  // provedor responsável pela confirmação, por estado (só rótulo do webhook)
  function providerFor(d) {
    switch (d.state) {
      case 'QUOTED': return d.channel === 'CRYPTO' ? 'on-chain' : 'banco';
      case 'DEPOSIT_CONFIRMED': return 'identidade';
      case 'COMPLIANCE_APPROVED': return d.channel === 'CRYPTO' ? 'liquidez' : 'exchange';
      case 'CONVERTED': case 'SETTLED': return 'liquidez';
      default: return 'interno';
    }
  }
  function rid() { return 'whk-' + Math.floor(Math.random() * 0xffffff).toString(16); }

  // Avanço do pipeline SEMPRE via webhook idempotente.
  function advanceViaWebhook(d) {
    var provider = providerFor(d), eventId = rid();
    state.lastWebhook = { opId: d.id, eventId: eventId, provider: provider };
    Promise.resolve(state.backend.advanceWebhook(provider, eventId, d.id))
      .then(function (r) { if (r && r.duplicate) toast('Webhook duplicado — ignorado.', 'ok'); return refresh(); })
      .catch(function (e) { toast(e.message, 'err'); refresh(); });
  }
  function replayWebhook() {
    var w = state.lastWebhook; if (!w) return;
    Promise.resolve(state.backend.advanceWebhook(w.provider, w.eventId, w.opId))
      .then(function (r) {
        toast(r && r.duplicate ? '↻ Webhook reentregue: duplicata ignorada — creditado 1×.' : 'Webhook processado.', 'ok');
        return refresh();
      }).catch(function (e) { toast(e.message, 'err'); refresh(); });
  }

  // ─────────────────── render ───────────────────
  function render() {
    var root = document.getElementById('app');
    root.innerHTML = topbar() + '<div class="layout">' + oplist() + '<div class="main">' + main() + '</div></div>';
    if (state.modal) { root.insertAdjacentHTML('beforeend', modal()); updatePreview(); }
    startTick();
  }

  // Atualiza só o contador da janela (sem re-render pesado a cada segundo).
  function startTick() {
    if (tickTimer) { clearInterval(tickTimer); tickTimer = null; }
    var d = state.detail;
    if (!d || d.state !== 'QUOTED' || !d.expiresAt) return;
    tickTimer = setInterval(function () {
      var el = document.getElementById('qttl');
      if (!el) { clearInterval(tickTimer); tickTimer = null; return; }
      var left = d.expiresAt - nowEpoch();
      el.textContent = fmtCountdown(left);
      if (left <= 0) { el.textContent = 'expirada'; clearInterval(tickTimer); tickTimer = null; }
    }, 1000);
  }

  function topbar() {
    var badge = state.backend.mode === 'API'
      ? '<span class="mode-badge api">● API · SQLite</span>'
      : '<span class="mode-badge">● LOCAL · localStorage</span>';
    return '<div class="topbar">' +
      '<div class="brand"><b>Squad <span class="fx">FX</span></b><small>console de operações</small></div>' + badge +
      '<div class="spacer"></div>' +
      '<label class="toggle"><input type="checkbox" id="autochk"' + (state.auto ? ' checked' : '') + '> auto</label>' +
      '<button class="tbtn ghost" data-action="seed">Popular exemplo</button>' +
      '<button class="tbtn ghost danger" data-action="reset">Reset</button>' +
      '<button class="tbtn primary" data-action="new">+ Nova operação</button>' +
    '</div>';
  }

  function oplist() {
    var cards = state.ops.length ? state.ops.map(function (o) {
      return '<button class="opcard ' + (o.id === state.selectedId ? 'sel' : '') + '" data-action="select" data-id="' + o.id + '">' +
        '<div class="row1"><span class="oid">' + o.id + ' ' + (o.channel === 'CRYPTO' ? '<span style="color:var(--teal)">◈</span>' : '<span style="color:var(--amber)">◆</span>') + (o.slippageAlert ? ' <span title="slippage acima da tolerância" style="color:var(--amber)">⚠</span>' : '') + '</span>' + pill(o.state) + '</div>' +
        '<div class="row1"><span class="amount">' + fmt(o.gross, o.currency) + '</span><span class="bnf">' + esc(o.beneficiary) + '</span></div>' +
      '</button>';
    }).join('') : '<div style="color:var(--dim);font-size:13px;padding:8px 4px">Nenhuma operação. Crie uma ou popule o exemplo.</div>';
    return '<div class="oplist"><div class="oplist-head"><span>Operações · ' + state.ops.length + '</span></div>' + cards + '</div>';
  }

  function main() {
    if (!state.detail) {
      return '<div class="empty"><h3>Selecione ou crie uma operação</h3>' +
        '<div>Cada operação é uma máquina de estados event-sourced.<br>Dirija o pipeline pelos botões e veja o ledger fechar em tempo real.</div></div>';
    }
    var d = state.detail;
    return detailHead(d) + stepper(d) + actions(d) +
      '<div class="panels">' + eventPanel(d) + ledgerPanel(d) + '</div>' + globalSection() + monitor();
  }

  // Read model derivado dos eventos: notificações + saúde da entrega de webhooks.
  function monitor() {
    var notes = state.notes || [];
    var rows = notes.length ? notes.slice(0, 12).map(function (n) {
      return '<div class="note ' + n.sev + '"><span class="dot"></span>' +
        '<span class="nmsg">' + esc(n.msg) + '</span>' +
        '<span class="nop">' + n.op + '</span></div>';
    }).join('') : '<div style="color:var(--dim);font-size:13px;padding:8px 4px">Sem notificações ainda.</div>';

    var w = state.whk || { delivered: 0, processed: 0 };
    var absorbed = Math.max(0, w.delivered - w.processed);
    var whkHtml =
      '<div class="whk-grid">' +
        '<div class="whk-cell"><span class="whk-n">' + w.delivered + '</span><span class="whk-l">entregas</span></div>' +
        '<div class="whk-cell"><span class="whk-n">' + w.processed + '</span><span class="whk-l">processadas</span></div>' +
        '<div class="whk-cell ' + (absorbed > 0 ? 'good' : '') + '"><span class="whk-n">' + absorbed + '</span><span class="whk-l">retries absorvidos</span></div>' +
      '</div>' +
      '<div style="padding:0 16px 14px;font-size:12px;color:var(--dim)">Provedores reentregam (at-least-once). O inbox idempotente credita 1× — a diferença é retry absorvido, não dinheiro duplicado.</div>';

    return '<div class="panels" style="margin-top:20px">' +
      '<div class="panel"><h4>Notificações · projeção de eventos</h4><div class="body notes">' + rows + '</div></div>' +
      '<div class="panel"><h4>Entrega de webhooks · idempotência</h4>' + whkHtml + '</div>' +
    '</div>';
  }

  function detailHead(d) {
    var usd = fmt(d.estimatedUsd, 'USD');
    var rateBit = d.channel === 'CRYPTO' ? 'stablecoin on-chain' : d.quotedRate + ' BRL/USD';
    return '<div class="dhead"><div>' +
      '<div class="oid">' + d.id + chanTag(d.channel) + '</div>' +
      '<div class="flow"><span class="brl">' + fmt(d.gross, d.entryCurrency) + '</span><span class="arrow">→</span><span class="usd">' + usd + '</span></div>' +
      '<div class="bnf">para ' + esc(d.beneficiary) + ' · spread ' + (d.fee / d.gross * 100).toFixed(1) + '% · ' + rateBit + '</div>' +
    '</div><div>' + pill(d.state) + '</div></div>';
  }

  function stepper(d) {
    var present = {}; d.events.forEach(function (e) { present[e.type] = true; });
    var crypto = d.channel === 'CRYPTO';
    var doneUpTo = -1; STEPS.forEach(function (s, i) { if (present[s[0]]) doneUpTo = i; });
    var next = doneUpTo + 1; if (crypto && next === 3) next = 4; // pula conversão
    var current = HAPPY.indexOf(d.state) !== -1 ? next : -1;

    var html = '<div class="stepper">' + STEPS.map(function (s, i) {
      var cls;
      if (crypto && i === 3) cls = 'skip';
      else if (i <= doneUpTo) cls = 'done';
      else if (i === current) cls = 'current';
      else cls = '';
      var lbl = (crypto && i === 3) ? 'Conversão <span style="font-size:9px">(N/A)</span>' : s[1];
      return '<div class="step ' + cls + '"><div class="bar"></div><div class="dot"></div><div class="lbl">' + lbl + '</div></div>';
    }).join('') + '</div>';

    if (d.conversion && d.conversion.slippage_alert) {
      html += branch('alert', '⚠ Slippage de ' + d.conversion.slippage_bps + ' bps na conversão (tolerância 100 bps) — preço executado fora da janela travada. Alerta de risco gerado, operação sinalizada.');
    }
    if (d.state === 'QUOTED') {
      var left = d.expiresAt ? d.expiresAt - nowEpoch() : TTL;
      var expired = left <= 0;
      html += branch(expired ? 'cancel' : 'review', '⏱ Trava de preço válida por ' + Math.round(TTL / 60) + ' min — restam <b id="qttl">' + fmtCountdown(left) + '</b>. Depósito fora da janela é recusado (deposit.expired), sem custo.');
    }
    else if (d.state === 'IN_REVIEW') html += branch('review', '⏸ Em revisão manual — a operação está pausada aguardando decisão de compliance.');
    else if (d.state === 'REFUNDING') html += branch('refund', '↩ Saga de estorno em andamento — devolvendo os fundos ao cliente.');
    else if (d.state === 'REFUNDED') html += branch('refund', '↩ Operação estornada — fundos devolvidos, ledger zerado.');
    else if (d.state === 'CANCELLED') {
      var expiredDep = d.events.some(function (e) { return e.type === 'deposit.expired'; });
      html += branch('cancel', expiredDep
        ? '✕ Cancelada — depósito chegou após a janela de ' + Math.round(TTL / 60) + ' min (deposit.expired), sem custo.'
        : '✕ Cancelada — janela de cotação expirou sem depósito, sem custo.');
    }
    else if (d.state === 'RECONCILED') html += branch('done', '✓ Concluída e conciliada — cada centavo de entrada bate com saída + taxas.');
    return html;
  }
  function branch(kind, txt) { return '<div class="branch-note ' + kind + '">' + txt + '</div>'; }

  function actions(d) {
    var s = d.state, id = d.id, crypto = d.channel === 'CRYPTO', btns = [];
    function go(label) { return '<button class="abtn go" data-action="advance" data-id="' + id + '">▶ ' + label + '</button>'; }
    function b(cls, act, label) { return '<button class="abtn ' + cls + '" data-action="' + act + '" data-id="' + id + '">' + label + '</button>'; }

    if (s === 'QUOTED') { btns.push(go('Confirmar depósito' + (crypto ? ' (on-chain)' : ' (PIX)'))); btns.push(b('warn', 'expire', 'Expirar janela')); }
    else if (s === 'DEPOSIT_CONFIRMED') { btns.push(go('Aprovar compliance')); btns.push(b('', 'review', 'Enviar p/ revisão')); btns.push(b('bad', 'reject', 'Reprovar (sanção)')); }
    else if (s === 'IN_REVIEW') { btns.push(b('approve', 'approve', '✓ Aprovar manualmente')); btns.push(b('bad', 'reject', '✕ Reprovar')); }
    else if (s === 'COMPLIANCE_APPROVED') {
      if (crypto) { btns.push(go('Liquidar (off-ramp)')); }
      else { btns.push(go('Executar conversão')); btns.push(b('warn', 'slippage', '⚡ Slippage alto')); btns.push(b('bad', 'fail', 'Falhar conversão')); btns.push(b('warn', 'lost', '⚠ Perder evento')); }
    }
    else if (s === 'CONVERTED') btns.push(go('Liquidar (off-ramp)'));
    else if (s === 'SETTLED') btns.push(go('Pagar (payout)'));
    else if (s === 'PAID_OUT') btns.push(go('Reconciliar & fechar'));
    else if (s === 'REFUNDING') btns.push(go('Concluir estorno'));
    else btns.push('<span class="hint">Operação em estado terminal — nada a fazer.</span>');

    // reentrega de webhook (prova idempotência) quando há um último webhook desta op
    if (state.lastWebhook && state.lastWebhook.opId === id && HAPPY.indexOf(s) !== -1) {
      btns.push('<button class="abtn" data-action="replay" data-id="' + id + '" title="Reenvia o mesmo provider_event_id">↻ Reentregar webhook</button>');
    }

    var note = '';
    if (HAPPY.indexOf(s) !== -1) note = '<span class="hint">▶ dispara um webhook idempotente do provedor <b>' + providerFor(d) + '</b>. Reentregar o mesmo é no-op.</span>';
    else if (s === 'COMPLIANCE_APPROVED' && !crypto) note = '<span class="hint">“Perder evento” simula a exchange executando sem gravar o fato → a reconciliação pega.</span>';
    if (note) btns.push(note);
    return '<div class="actions">' + btns.join('') + '</div>';
  }

  function evSummary(e) {
    var p = e.payload;
    switch (e.type) {
      case 'quote.created': return fmt(p.gross, p.entry_currency) + ' · spread ' + (p.fee_bps / 100) + '%' + (p.iof ? ' · IOF ' + fmt(p.iof, p.entry_currency) : '') + ' · ' + (p.channel === 'CRYPTO' ? 'trilho on-chain' : p.quoted_rate + ' BRL/USD');
      case 'deposit.confirmed': return p.channel + ' · ' + fmt(p.amount, p.currency) + ' · ' + p.provider_ref;
      case 'deposit.expired': return 'depósito fora da janela de ' + Math.round(TTL / 60) + ' min — recusado';
      case 'quote.expired': return 'janela de cotação expirou';
      case 'compliance.review_required': return p.reason;
      case 'compliance.approved': return 'screening ' + p.screening_ref;
      case 'compliance.rejected': return p.reason;
      case 'conversion.executed': return fmt(p.net_brl, 'BRL') + ' → ' + fmt(p.usdc_out, 'USDC') + ' · taxa ' + p.executed_rate + ' · slippage ' + p.slippage_bps + 'bps' + (p.slippage_alert ? ' ⚠ ALERTA' : '');
      case 'conversion.failed': return p.reason;
      case 'settlement.completed': return p.channel === 'CRYPTO' ? (fmt(p.net_usdc, 'USDC') + ' → ' + fmt(p.usd_out, 'USD')) : (fmt(p.usdc_in, 'USDC') + ' → ' + fmt(p.usd_out, 'USD'));
      case 'payout.completed': return fmt(p.usd, 'USD') + ' · ' + p.provider_ref;
      case 'operation.reconciled': return 'ledger conferido, operação encerrada';
      case 'refund.initiated': return 'motivo: ' + p.reason + ' · ' + fmt(p.amount, p.currency);
      case 'refund.completed': return fmt(p.amount, p.currency) + ' · ' + p.provider_ref;
      case 'operation.cancelled': return p.reason;
      default: return '';
    }
  }
  function isFailEvt(t) { return /expired|failed|rejected|review|cancelled/.test(t); }

  function eventPanel(d) {
    var rows = d.events.map(function (e) {
      return '<div class="evt">' +
        '<span class="seq">' + String(e.seq).padStart(2, '0') + '</span>' +
        '<span class="name ' + (isFailEvt(e.type) ? 'fail' : '') + '">' + e.type + '</span>' +
        '<span class="meta">v' + e.aggregate_version + '</span>' +
        '<span class="sub">' + esc(evSummary(e)) + '</span>' +
      '</div>';
    }).join('');
    return '<div class="panel"><h4>Log de eventos · a fonte da verdade</h4><div class="body">' + rows + '</div></div>';
  }

  function ledgerPanel(d) {
    var rows = d.ledger.length ? d.ledger.map(function (l) {
      return '<tr><td class="acc">' + l.account + '</td><td class="val ' + (l.minor < 0 ? 'neg' : '') + '">' + fmt(l.minor, l.currency) + '</td></tr>';
    }).join('') : '<tr><td class="acc" style="color:var(--dim)">— sem lançamentos ainda —</td><td></td></tr>';
    var chips = ['BRL', 'USDC', 'USD'].filter(function (c) { return d.trialBalance[c] !== undefined; }).map(function (c) {
      var v = d.trialBalance[c] || 0;
      return '<span class="tb-chip ' + (v === 0 ? '' : 'bad') + '">' + (v === 0 ? '✓' : '✗') + ' ' + c + ' ' + fmt(v, c) + '</span>';
    }).join('');
    return '<div class="panel"><h4>Ledger da operação · dupla entrada</h4><table class="ltab"><tbody>' + rows + '</tbody></table>' +
      '<div class="tb-chips">' + chips + '</div></div>';
  }

  function globalSection() {
    var flagged = state.recon.filter(function (r) { return !r.ok; });
    var reconRows = state.recon.length ? state.recon.map(function (r) {
      return '<tr class="' + (r.ok ? '' : 'bad') + '">' +
        '<td class="acc"><span class="nop">' + (r.op || '—') + '</span></td>' +
        '<td class="acc">' + r.account + '</td><td>' + fmt(r.ledger, r.currency) + '</td><td>' + fmt(r.provider, r.currency) + '</td>' +
        '<td>' + (r.diff === 0 ? '—' : fmt(r.diff, r.currency)) + '</td>' +
        '<td class="' + (r.ok ? 'ok' : 'flag') + '">' + (r.ok ? '✓ concilia' : '✗ DIVERGE') + '</td></tr>';
    }).join('') : '<tr><td class="acc" style="color:var(--dim)" colspan="6">sem contas de custódia com movimento</td></tr>';
    var summary = flagged.length
      ? '<div class="recon-summary bad">✗ ' + flagged.length + ' divergência(s) → operação sobe para investigação manual.</div>'
      : '<div class="recon-summary ok">✓ Tudo conciliado — extratos dos provedores batem com o ledger.</div>';

    var provRows = state.providers.length ? state.providers.map(function (pv) {
      return '<tr><td class="acc">' + pv.account + '</td><td class="val">' + fmt(pv.minor, pv.currency) + '</td></tr>';
    }).join('') : '<tr><td class="acc" style="color:var(--dim)">— sem movimento —</td><td></td></tr>';

    var gtb = state.global ? state.global.trialBalance : {};
    var gchips = Object.keys(gtb).map(function (c) {
      var v = gtb[c] || 0;
      return '<span class="tb-chip ' + (v === 0 ? '' : 'bad') + '">' + (v === 0 ? '✓' : '✗') + ' ' + c + ' ' + fmt(v, c) + '</span>';
    }).join('') || '<span class="tb-chip">sem dados</span>';

    return '<div class="global"><h3>Visão global · conciliação entre provedores</h3>' +
      '<table class="recon"><thead><tr><th>Operação</th><th>Conta de custódia</th><th>Nosso ledger</th><th>Extrato do provedor</th><th>Δ</th><th>Status</th></tr></thead><tbody>' + reconRows + '</tbody></table>' +
      summary +
      '<div class="panels" style="margin-top:20px">' +
        '<div class="panel"><h4>Extratos dos provedores · mundo real</h4><table class="ltab"><tbody>' + provRows + '</tbody></table></div>' +
        '<div class="panel"><h4>Balancete global · deve somar zero por moeda</h4><div class="tb-chips" style="border-top:none">' + gchips + '</div>' +
          '<div style="padding:0 16px 14px;font-size:12px;color:var(--dim)">Soma de todos os lançamentos. Num ledger íntegro, cada moeda fecha em zero.</div></div>' +
      '</div></div>';
  }

  // ─────────────────── modal ───────────────────
  function modal() {
    var crypto = state.modalChannel === 'CRYPTO';
    var amountLabel = crypto ? 'Stablecoin a enviar (USDC)' : 'Valor a enviar (R$)';
    var amountVal = crypto ? '1000.000000' : '5000.00';
    var rateRow = crypto ? '' :
      '<div class="field"><label>Taxa de câmbio (BRL por USD)</label><input id="f-rate" type="number" step="0.01" value="5.00"></div>';
    return '<div class="overlay" data-action="modal-bg"><div class="modal" data-stop="1">' +
      '<h3>Nova operação de câmbio</h3><p class="sub">Trava a cotação. O dinheiro só se move quando as confirmações chegarem.</p>' +
      '<div class="field"><label>Trilho de entrada</label><div class="seg">' +
        '<button class="seg-btn ' + (!crypto ? 'on' : '') + '" data-action="ch-fiat">◆ FIAT · PIX (BRL)</button>' +
        '<button class="seg-btn ' + (crypto ? 'on' : '') + '" data-action="ch-crypto">◈ CRYPTO · on-chain (USDC)</button>' +
      '</div></div>' +
      '<div class="field"><label>' + amountLabel + '</label><input id="f-amount" type="number" step="0.01" value="' + amountVal + '"></div>' +
      rateRow +
      '<div class="field"><label>Spread (%)</label><input id="f-spread" type="number" step="0.1" value="2.0"></div>' +
      '<div class="field"><label>Beneficiário</label><input id="f-bnf" type="text" value="ACME Corp (US)"></div>' +
      '<div class="preview" id="f-preview"></div>' +
      '<div class="modal-actions"><button class="tbtn ghost" data-action="modal-close">Cancelar</button>' +
      '<button class="tbtn primary" data-action="create-submit">Criar cotação</button></div>' +
    '</div></div>';
  }
  function updatePreview() {
    var el = document.getElementById('f-preview'); if (!el) return;
    var crypto = state.modalChannel === 'CRYPTO';
    var cur = crypto ? 'USDC' : 'BRL', scale = crypto ? 1000000 : 100;
    var amount = Math.round((parseFloat(document.getElementById('f-amount').value) || 0) * scale);
    var rate = crypto ? 1 : (parseFloat((document.getElementById('f-rate') || {}).value) || 1);
    var spread = parseFloat(document.getElementById('f-spread').value) || 0;
    var fee = Math.floor(amount * (spread * 100) / 10000);
    var iof = crypto ? 0 : Math.floor(amount * IOF_BPS / 10000);
    var net = amount - fee - iof;
    var usd = crypto ? Math.floor(net / 10000) : Math.round(net / rate);
    el.innerHTML = 'Entrada: <span class="' + (crypto ? 'teal' : 'amber') + '">' + fmt(amount, cur) + '</span><br>' +
      '− spread ' + spread + '%: ' + fmt(fee, cur) + '<br>' +
      (crypto ? '' : '− IOF ' + (IOF_BPS / 100) + '%: ' + fmt(iof, cur) + '<br>') +
      'líquido: ' + fmt(net, cur) + (crypto ? ' (off-ramp direto)' : ' ÷ ' + rate) + '<br>' +
      'saída ≈ <span class="teal">' + fmt(usd, 'USD') + '</span>';
  }

  // ─────────────────── seed ───────────────────
  async function seed() {
    var b = state.backend;
    await b.reset();
    await b.createOperation(320000, 5.03, 150, 'Mendez Trading (MX)', 'FIAT');
    var a = await b.createOperation(500000, 5.00, 200, 'ACME Corp (US)', 'FIAT');
    // caminho feliz por webhook idempotente + 1 reentrega (popula o painel de entregas)
    var provs = ['banco', 'identidade', 'exchange', 'liquidez', 'liquidez', 'interno'];
    for (var i = 0; i < 6; i++) {
      var eid = 'whk-seed-' + a + '-' + i;
      await b.advanceWebhook(provs[i], eid, a);
      if (i === 0) await b.advanceWebhook(provs[i], eid, a); // retry do mesmo event_id → absorvido
    }
    var cr = await b.createOperation(1500000000, 1, 180, 'Yamada K.K. (JP)', 'CRYPTO'); // 1.500 USDC
    for (var j = 0; j < 5; j++) await b.advance(cr);
    var mid = await b.createOperation(1200000, 4.98, 180, 'Duarte Imports (PT)', 'FIAT');
    await b.advance(mid); await b.advance(mid); await b.advance(mid);
    var slip = await b.createOperation(680000, 5.02, 190, 'Vitra AG (CH)', 'FIAT');
    await b.advance(slip); await b.advance(slip); await b.convertHighSlippage(slip);
    var rev = await b.createOperation(750000, 5.01, 220, 'Kaya Ltd (KE)', 'FIAT');
    await b.advance(rev); await b.flagReview(rev);
    var ref = await b.createOperation(90000, 5.05, 250, 'Nkosi Ltd (ZA)', 'FIAT');
    await b.advance(ref); await b.rejectCompliance(ref); await b.advance(ref);
    state.selectedId = a;
  }

  // ─────────────────── auto ───────────────────
  function setAuto(on) {
    state.auto = on;
    if (autoTimer) { clearInterval(autoTimer); autoTimer = null; }
    if (on) {
      autoTimer = setInterval(function () {
        var d = state.detail;
        if (!d || d.terminal || d.state === 'IN_REVIEW') { setAuto(false); render(); return; }
        advanceViaWebhook(d);
      }, 1500);
    }
  }

  // ─────────────────── toast ───────────────────
  var toastTimer = null;
  function toast(msg, kind) {
    var old = document.querySelector('.toast'); if (old) old.remove();
    var el = document.createElement('div'); el.className = 'toast ' + (kind || ''); el.textContent = msg;
    document.body.appendChild(el);
    if (toastTimer) clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.remove(); }, 3400);
  }

  // ─────────────────── events ───────────────────
  document.addEventListener('click', function (ev) {
    var t = ev.target.closest('[data-action]'); if (!t) return;
    var act = t.getAttribute('data-action'), id = t.getAttribute('data-id');
    switch (act) {
      case 'new': state.modal = true; render(); break;
      case 'modal-close': state.modal = false; render(); break;
      case 'modal-bg': if (ev.target === t) { state.modal = false; render(); } break;
      case 'ch-fiat': state.modalChannel = 'FIAT'; render(); break;
      case 'ch-crypto': state.modalChannel = 'CRYPTO'; render(); break;
      case 'create-submit': submitCreate(); break;
      case 'select': state.selectedId = id; refresh(); break;
      case 'advance': advanceViaWebhook(state.detail); break;
      case 'replay': replayWebhook(); break;
      case 'expire': call(state.backend.expireQuote(id), 'Janela expirada — operação cancelada.'); break;
      case 'review': call(state.backend.flagReview(id), 'Enviada para revisão manual.'); break;
      case 'approve': call(state.backend.approveCompliance(id), 'Compliance aprovado.'); break;
      case 'reject': call(state.backend.rejectCompliance(id), 'Reprovada — estorno iniciado.'); break;
      case 'fail': call(state.backend.failConversion(id), 'Conversão falhou — estorno iniciado.'); break;
      case 'slippage': call(state.backend.convertHighSlippage(id), '⚠ Conversão executada com slippage acima da tolerância — alerta gerado.'); break;
      case 'lost': call(state.backend.injectLostEvent(id), 'Evento perdido injetado — veja a reconciliação.'); break;
      case 'seed': call(seed(), 'Exemplo populado.'); break;
      case 'reset': if (confirm('Apagar todas as operações?')) call(state.backend.reset(), 'Zerado.'); break;
    }
  });
  document.addEventListener('input', function (ev) {
    if (['f-amount', 'f-rate', 'f-spread'].indexOf(ev.target.id) !== -1) updatePreview();
  });
  document.addEventListener('change', function (ev) { if (ev.target.id === 'autochk') setAuto(ev.target.checked); });

  function submitCreate() {
    var crypto = state.modalChannel === 'CRYPTO', scale = crypto ? 1000000 : 100;
    var amount = Math.round((parseFloat(document.getElementById('f-amount').value) || 0) * scale);
    var rate = crypto ? 1 : (parseFloat((document.getElementById('f-rate') || {}).value) || 0);
    var spread = parseFloat(document.getElementById('f-spread').value) || 0;
    var bnf = document.getElementById('f-bnf').value || 'Beneficiário Intl.';
    if (amount <= 0 || rate <= 0) { toast('Valor e taxa devem ser positivos.', 'err'); return; }
    state.modal = false;
    Promise.resolve(state.backend.createOperation(amount, rate, Math.round(spread * 100), bnf, state.modalChannel))
      .then(function (id) { state.selectedId = id; return refresh(); })
      .then(function () { toast('Operação criada.', 'ok'); })
      .catch(function (e) { toast(e.message, 'err'); render(); });
  }

  // ─────────────────── boot ───────────────────
  window.SquadFXConsole = {
    start: function (backend, opts) {
      state.backend = backend; opts = opts || {};
      Promise.resolve(state.backend.listOperations()).then(function (ops) {
        if (opts.autoSeed && (!ops || ops.length === 0)) return seed();
      }).catch(function () {}).then(function () { return refresh(); });
    },
  };
})();
