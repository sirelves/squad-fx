/**
 * Squad FX — motor de domínio (JS), espelho fiel do núcleo em PHP.
 *
 * Event sourcing, state machine, ledger de dupla entrada, saga de compensação,
 * webhook idempotente, dois trilhos de entrada (FIAT/PIX e CRYPTO/on-chain).
 * A ÚNICA verdade persistida é o log de eventos; todo o resto é projeção.
 *
 * Nomes de eventos no padrão da spec do Daniel: quote.created, deposit.confirmed…
 */
(function (global) {
  'use strict';

  // ─────────────── Money / Currency ───────────────
  var CURRENCIES = { BRL: { code: 'BRL', decimals: 2 }, USD: { code: 'USD', decimals: 2 }, USDC: { code: 'USDC', decimals: 6 } };
  var scaleOf = function (c) { return Math.pow(10, CURRENCIES[c].decimals); };

  function formatMoney(minor, cur) {
    var d = CURRENCIES[cur].decimals, v = minor / scaleOf(cur);
    if (cur === 'BRL') return 'R$ ' + v.toLocaleString('pt-BR', { minimumFractionDigits: d, maximumFractionDigits: d });
    if (cur === 'USD') return '$ ' + v.toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d });
    return v.toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d }) + ' USDC';
  }

  // ─────────────── State machine ───────────────
  var State = {
    QUOTED: 'QUOTED', DEPOSIT_CONFIRMED: 'DEPOSIT_CONFIRMED', IN_REVIEW: 'IN_REVIEW',
    COMPLIANCE_APPROVED: 'COMPLIANCE_APPROVED', CONVERTED: 'CONVERTED', SETTLED: 'SETTLED',
    PAID_OUT: 'PAID_OUT', RECONCILED: 'RECONCILED', REFUNDING: 'REFUNDING',
    REFUNDED: 'REFUNDED', CANCELLED: 'CANCELLED', FAILED: 'FAILED',
  };
  var TERMINAL = new Set([State.RECONCILED, State.REFUNDED, State.CANCELLED]);
  var CHANNEL = { FIAT: 'FIAT', CRYPTO: 'CRYPTO' };
  var QUOTE_TTL_SECONDS = 900; // 15 min
  var IOF_BPS = 38;            // 0,38% imposto sobre operação de câmbio (FIAT)
  function nowEpoch() { return Math.floor(new Date().getTime() / 1000); }

  function limitsFor(currency) {
    if (currency === 'USDC') return [10000000, 200000000000]; // 10 – 200.000 USDC
    return [10000, 5000000]; // R$ 100 – R$ 50.000
  }

  class DomainError extends Error {}
  class ConcurrencyError extends Error {}

  class FxOperation {
    constructor(id) {
      this.id = id; this.version = 0; this.uncommitted = []; this.state = null;
      this.channel = CHANNEL.FIAT; this.entryCurrency = 'BRL';
      this.gross = 0; this.fee = 0; this.iof = 0; this.net = 0; this.quotedRate = 0;
      this.beneficiary = 'Beneficiário Intl.'; this.expiresAt = 0; this.usdcOut = null; this.usdOut = null;
    }

    static quote(id, grossMinor, rate, feeBps, beneficiary, channel, createdAtEpoch) {
      channel = (String(channel).toUpperCase() === CHANNEL.CRYPTO) ? CHANNEL.CRYPTO : CHANNEL.FIAT;
      var entry = channel === CHANNEL.CRYPTO ? 'USDC' : 'BRL';
      if (grossMinor <= 0) throw new DomainError('Valor da cotação deve ser positivo.');
      if (rate <= 0) throw new DomainError('Taxa de câmbio deve ser positiva.');
      var lim = limitsFor(entry);
      if (grossMinor < lim[0] || grossMinor > lim[1]) {
        throw new DomainError('Valor fora dos limites da operação (' + formatMoney(lim[0], entry) + ' – ' + formatMoney(lim[1], entry) + ').');
      }
      var fee = Math.floor((grossMinor * feeBps) / 10000);
      var iofBps = channel === CHANNEL.FIAT ? IOF_BPS : 0;
      var iof = Math.floor((grossMinor * iofBps) / 10000);
      var net = grossMinor - fee - iof;
      var op = new FxOperation(id);
      op._record('quote.created', {
        gross: grossMinor, fee: fee, iof: iof, net: net, quoted_rate: rate, fee_bps: feeBps, iof_bps: iofBps,
        beneficiary: beneficiary || 'Beneficiário Intl.', channel: channel, entry_currency: entry,
        quote_ttl_seconds: QUOTE_TTL_SECONDS, expires_at: createdAtEpoch > 0 ? createdAtEpoch + QUOTE_TTL_SECONDS : 0,
      });
      return op;
    }

    static reconstitute(id, history) { var op = new FxOperation(id); history.forEach(function (e) { op._apply(e); }); return op; }

    confirmDeposit(ref, amountMinor, now) {
      this._assert(State.QUOTED);
      if (this.expiresAt > 0 && now > 0 && now > this.expiresAt) {
        this._record('deposit.expired', { reason: 'deposit_after_quote_window', received_at: now });
        this._record('operation.cancelled', { reason: 'deposit_window_expired' });
        return;
      }
      if (amountMinor !== this.gross) throw new DomainError('Depósito diverge do cotado.');
      this._record('deposit.confirmed', { provider_ref: ref, amount: amountMinor, currency: this.entryCurrency, channel: this.channel });
    }
    expireQuote() {
      this._assert(State.QUOTED);
      this._record('quote.expired', {});
      this._record('operation.cancelled', { reason: 'quote_window_expired' });
    }
    flagComplianceReview(reason) { this._assert(State.DEPOSIT_CONFIRMED); this._record('compliance.review_required', { reason: reason }); }
    approveCompliance(ref) { this._assert(State.DEPOSIT_CONFIRMED, State.IN_REVIEW); this._record('compliance.approved', { screening_ref: ref }); }
    rejectCompliance(reason) {
      this._assert(State.DEPOSIT_CONFIRMED, State.IN_REVIEW);
      this._record('compliance.rejected', { reason: reason });
      this._record('refund.initiated', { reason: 'compliance_rejected', amount: this.gross, currency: this.entryCurrency });
    }
    executeConversion(execRate, tolBps) {
      this._assert(State.COMPLIANCE_APPROVED);
      if (this.channel !== CHANNEL.FIAT) throw new DomainError('Conversão só no trilho FIAT — no CRYPTO os fundos já entram em stablecoin.');
      var usdcDecimal = (this.net / scaleOf('BRL')) / execRate;
      var usdcOut = Math.round(usdcDecimal * scaleOf('USDC'));
      var slip = Math.round((Math.abs(execRate - this.quotedRate) / this.quotedRate) * 10000);
      this._record('conversion.executed', {
        executed_rate: execRate, net_brl: this.net, fee_brl: this.fee, iof_brl: this.iof,
        usdc_out: usdcOut, slippage_bps: slip, slippage_alert: slip > tolBps,
      });
    }
    failConversion(reason) {
      this._assert(State.COMPLIANCE_APPROVED);
      if (this.channel !== CHANNEL.FIAT) throw new DomainError('Falha de conversão só se aplica ao trilho FIAT.');
      this._record('conversion.failed', { reason: reason });
      this._record('refund.initiated', { reason: 'conversion_failed', amount: this.gross, currency: this.entryCurrency });
    }
    completeSettlement() {
      var scaleGap = scaleOf('USDC') / scaleOf('USD');
      if (this.channel === CHANNEL.CRYPTO) {
        this._assert(State.COMPLIANCE_APPROVED);
        var usdcIn = this.usdcOut;
        this._record('settlement.completed', {
          channel: CHANNEL.CRYPTO, gross_usdc: this.gross, fee_usdc: this.fee, net_usdc: this.net,
          usdc_in: usdcIn, usd_out: Math.floor(usdcIn / scaleGap),
        });
        return;
      }
      this._assert(State.CONVERTED);
      this._record('settlement.completed', { channel: CHANNEL.FIAT, usdc_in: this.usdcOut, usd_out: Math.floor(this.usdcOut / scaleGap) });
    }
    completePayout(ref) { this._assert(State.SETTLED); this._record('payout.completed', { provider_ref: ref, usd: this.usdOut }); }
    reconcile() { this._assert(State.PAID_OUT); this._record('operation.reconciled', {}); }
    completeRefund(ref) { this._assert(State.REFUNDING); this._record('refund.completed', { provider_ref: ref, amount: this.gross, currency: this.entryCurrency }); }

    _record(type, payload) {
      var e = { type: type, aggregate_id: this.id, aggregate_version: this.version + 1, payload: payload };
      this._apply(e); this.uncommitted.push(e);
    }
    _apply(e) {
      this.version = e.aggregate_version; var p = e.payload;
      switch (e.type) {
        case 'quote.created':
          this.channel = p.channel || CHANNEL.FIAT; this.entryCurrency = p.entry_currency || 'BRL';
          this.gross = p.gross; this.fee = p.fee; this.iof = p.iof || 0; this.net = p.net; this.quotedRate = p.quoted_rate;
          this.beneficiary = p.beneficiary; this.expiresAt = p.expires_at || 0; this.state = State.QUOTED; break;
        case 'deposit.confirmed':
          if (this.channel === CHANNEL.CRYPTO) this.usdcOut = this.net;
          this.state = State.DEPOSIT_CONFIRMED; break;
        case 'deposit.expired': break;
        case 'quote.expired': break;
        case 'operation.cancelled': this.state = State.CANCELLED; break;
        case 'compliance.review_required': this.state = State.IN_REVIEW; break;
        case 'compliance.approved': this.state = State.COMPLIANCE_APPROVED; break;
        case 'compliance.rejected': this.state = State.FAILED; break;
        case 'conversion.executed': this.usdcOut = p.usdc_out; this.state = State.CONVERTED; break;
        case 'conversion.failed': this.state = State.FAILED; break;
        case 'settlement.completed': this.usdOut = p.usd_out; this.state = State.SETTLED; break;
        case 'payout.completed': this.state = State.PAID_OUT; break;
        case 'operation.reconciled': this.state = State.RECONCILED; break;
        case 'refund.initiated': this.state = State.REFUNDING; break;
        case 'refund.completed': this.state = State.REFUNDED; break;
      }
    }
    _assert() {
      var allowed = Array.prototype.slice.call(arguments);
      if (allowed.indexOf(this.state) === -1) throw new DomainError('Transição inválida: ' + this.id + ' está ' + this.state + ', esperado ' + allowed.join(' | ') + '.');
    }
    pull() { var e = this.uncommitted; this.uncommitted = []; return e; }
  }

  // ─────────────── Ledger (projeção) ───────────────
  function ledgerPostings(event) {
    var p = event.payload;
    switch (event.type) {
      case 'deposit.confirmed':
        return (p.currency === 'USDC')
          ? [['wallet_usdc', p.amount, 'USDC'], ['customer_hold_usdc', -p.amount, 'USDC']]
          : [['bank_brl', p.amount, 'BRL'], ['customer_hold_brl', -p.amount, 'BRL']];
      case 'conversion.executed':
        return [
          ['customer_hold_brl', p.fee_brl, 'BRL'], ['fee_revenue_brl', -p.fee_brl, 'BRL'],
          ['customer_hold_brl', p.iof_brl || 0, 'BRL'], ['tax_payable_brl', -(p.iof_brl || 0), 'BRL'],
          ['bank_brl', -p.net_brl, 'BRL'], ['customer_hold_brl', p.net_brl, 'BRL'],
          ['exchange_usdc', p.usdc_out, 'USDC'], ['conversion_suspense_usdc', -p.usdc_out, 'USDC'],
        ];
      case 'settlement.completed':
        if (p.channel === 'CRYPTO') return [
          ['customer_hold_usdc', p.fee_usdc, 'USDC'], ['fee_revenue_usdc', -p.fee_usdc, 'USDC'],
          ['wallet_usdc', -p.net_usdc, 'USDC'], ['customer_hold_usdc', p.net_usdc, 'USDC'],
          ['liquidity_usd', p.usd_out, 'USD'], ['conversion_suspense_usd', -p.usd_out, 'USD'],
        ];
        return [
          ['exchange_usdc', -p.usdc_in, 'USDC'], ['liquidity_usdc', p.usdc_in, 'USDC'],
          ['liquidity_usdc', -p.usdc_in, 'USDC'], ['conversion_suspense_usdc', p.usdc_in, 'USDC'],
          ['liquidity_usd', p.usd_out, 'USD'], ['conversion_suspense_usd', -p.usd_out, 'USD'],
        ];
      case 'payout.completed':
        return [['liquidity_usd', -p.usd, 'USD'], ['beneficiary_usd', p.usd, 'USD']];
      case 'refund.completed':
        return (p.currency === 'USDC')
          ? [['wallet_usdc', -p.amount, 'USDC'], ['customer_hold_usdc', p.amount, 'USDC']]
          : [['bank_brl', -p.amount, 'BRL'], ['customer_hold_brl', p.amount, 'BRL']];
      default: return [];
    }
  }

  class Ledger {
    constructor() { this.balances = {}; }
    project(event) {
      var postings = ledgerPostings(event);
      if (!postings.length) return;
      var sums = {};
      postings.forEach(function (r) { sums[r[2]] = (sums[r[2]] || 0) + r[1]; });
      Object.keys(sums).forEach(function (c) { if (sums[c] !== 0) throw new Error('Partida desbalanceada em ' + event.type + ' (' + c + '): ' + sums[c]); });
      var self = this;
      postings.forEach(function (r) {
        if (!self.balances[r[0]]) self.balances[r[0]] = { minor: 0, currency: r[2] };
        self.balances[r[0]].minor += r[1];
      });
    }
    balance(account) { return this.balances[account] ? this.balances[account].minor : 0; }
    nonZero() {
      var self = this;
      return Object.keys(this.balances).filter(function (k) { return self.balances[k].minor !== 0; })
        .map(function (k) { return { account: k, minor: self.balances[k].minor, currency: self.balances[k].currency }; });
    }
    trialBalance() {
      var t = {}, self = this;
      Object.keys(this.balances).forEach(function (k) { var b = self.balances[k]; t[b.currency] = (t[b.currency] || 0) + b.minor; });
      return t;
    }
  }

  // ─────────────── Provider mirror (mundo real) ───────────────
  function providerEffects(event) {
    var p = event.payload;
    switch (event.type) {
      case 'deposit.confirmed':
        return (p.currency === 'USDC') ? [['wallet_usdc', p.amount, 'USDC']] : [['bank_brl', p.amount, 'BRL']];
      case 'conversion.executed':
        return [['bank_brl', -p.net_brl, 'BRL'], ['exchange_usdc', p.usdc_out, 'USDC']];
      case 'settlement.completed':
        return (p.channel === 'CRYPTO')
          ? [['wallet_usdc', -p.net_usdc, 'USDC'], ['liquidity_usd', p.usd_out, 'USD']]
          : [['exchange_usdc', -p.usdc_in, 'USDC'], ['liquidity_usd', p.usd_out, 'USD']];
      case 'payout.completed': return [['liquidity_usd', -p.usd, 'USD']];
      case 'refund.completed':
        return (p.currency === 'USDC') ? [['wallet_usdc', -p.amount, 'USDC']] : [['bank_brl', -p.amount, 'BRL']];
      default: return [];
    }
  }
  var RECONCILED_ACCOUNTS = { bank_brl: 'BRL', wallet_usdc: 'USDC', exchange_usdc: 'USDC', liquidity_usd: 'USD' };

  // ─────────────── Notificações (projeção derivada dos eventos) ───────────────
  function notificationFor(e) {
    var p = e.payload, id = e.aggregate_id;
    switch (e.type) {
      case 'compliance.review_required': return { sev: 'warn', msg: 'Revisão manual de compliance necessária', op: id };
      case 'compliance.rejected': return { sev: 'error', msg: 'Compliance reprovou — estorno iniciado', op: id };
      case 'conversion.executed': return p.slippage_alert ? { sev: 'warn', msg: 'Slippage de ' + p.slippage_bps + ' bps acima da tolerância', op: id } : null;
      case 'conversion.failed': return { sev: 'error', msg: 'Conversão falhou — estorno iniciado', op: id };
      case 'deposit.expired': return { sev: 'info', msg: 'Depósito fora da janela — operação cancelada', op: id };
      case 'quote.expired': return { sev: 'info', msg: 'Cotação expirada — operação cancelada', op: id };
      case 'refund.completed': return { sev: 'info', msg: 'Estorno concluído', op: id };
      case 'operation.reconciled': return { sev: 'success', msg: 'Operação conciliada e encerrada', op: id };
      default: return null;
    }
  }

  // ─────────────── Engine ───────────────
  class Engine {
    constructor(storage) { this.storage = storage || memoryStorage(); this._load(); }
    _load() {
      this.events = readJson(this.storage, 'squadfx.events', []);
      this.providers = readJson(this.storage, 'squadfx.providers', {});
      this.webhooks = readJson(this.storage, 'squadfx.webhooks', {});
      this.counter = readJson(this.storage, 'squadfx.counter', 1000);
      this.whkDelivered = readJson(this.storage, 'squadfx.whkDelivered', 0);
    }
    _persist() {
      this.storage.setItem('squadfx.events', JSON.stringify(this.events));
      this.storage.setItem('squadfx.providers', JSON.stringify(this.providers));
      this.storage.setItem('squadfx.webhooks', JSON.stringify(this.webhooks));
      this.storage.setItem('squadfx.counter', JSON.stringify(this.counter));
      this.storage.setItem('squadfx.whkDelivered', JSON.stringify(this.whkDelivered));
    }
    _streamFor(id) { return this.events.filter(function (e) { return e.aggregate_id === id; }); }
    _versionOf(id) { var s = this._streamFor(id); return s.length ? s[s.length - 1].aggregate_version : 0; }
    _load_(id) { var s = this._streamFor(id); if (!s.length) throw new DomainError('Operação ' + id + ' não existe.'); return FxOperation.reconstitute(id, s); }

    _save(op) {
      var news = op.pull(); if (!news.length) return;
      if (this._versionOf(op.id) !== op.version - news.length) throw new ConcurrencyError('Conflito de concorrência em ' + op.id);
      var self = this;
      news.forEach(function (e) {
        e.seq = self.events.length + 1; e.occurred_at = new Date().toISOString();
        self.events.push(e); self._mirror(e);
      });
      this._persist();
    }
    _mirror(event) {
      var self = this, id = event.aggregate_id;
      providerEffects(event).forEach(function (r) {
        if (!self.providers[id]) self.providers[id] = {};
        if (!self.providers[id][r[0]]) self.providers[id][r[0]] = { minor: 0, currency: r[2] };
        self.providers[id][r[0]].minor += r[1];
      });
    }
    createOperation(grossMinor, rate, feeBps, beneficiary, channel) {
      var id = 'op-' + (++this.counter);
      this._save(FxOperation.quote(id, grossMinor, rate, feeBps, beneficiary, channel, nowEpoch()));
      return id;
    }

    // Webhook idempotente: toda entrega conta (retry), mas processa 1x.
    ingestWebhook(providerEventId, provider, opId) {
      this.whkDelivered = (this.whkDelivered || 0) + 1;
      if (this.webhooks[providerEventId]) { this._persist(); return { duplicate: true }; }
      this.webhooks[providerEventId] = { provider: provider, at: new Date().toISOString() };
      this._persist();
      this.advance(opId);
      return { duplicate: false };
    }

    advance(id) {
      var op = this._load_(id);
      switch (op.state) {
        case State.QUOTED: op.confirmDeposit((op.channel === CHANNEL.CRYPTO ? '0x' : 'pix-') + rnd(), op.gross, nowEpoch()); break;
        case State.DEPOSIT_CONFIRMED: op.approveCompliance('scr-' + rnd()); break;
        case State.IN_REVIEW: throw new DomainError('Operação em revisão manual — decida aprovar ou reprovar.');
        case State.COMPLIANCE_APPROVED:
          if (op.channel === CHANNEL.CRYPTO) op.completeSettlement();
          else op.executeConversion(round2(op.quotedRate * 1.004), 100);
          break;
        case State.CONVERTED: op.completeSettlement(); break;
        case State.SETTLED: op.completePayout('swift-' + rnd()); break;
        case State.PAID_OUT: op.reconcile(); break;
        case State.REFUNDING: op.completeRefund('refund-' + rnd()); break;
        default: throw new DomainError('Operação em estado terminal: ' + op.state);
      }
      this._save(op);
    }

    // Executa a conversão a uma taxa fora da tolerância → dispara slippage_alert.
    convertHighSlippage(id) {
      var op = this._load_(id);
      if (op.channel !== CHANNEL.FIAT) throw new DomainError('Slippage só se aplica ao trilho FIAT (conversão na exchange).');
      op.executeConversion(round2(op.quotedRate * 1.03), 100); // ~300 bps vs tolerância 100
      this._save(op);
    }
    flagReview(id) { var op = this._load_(id); op.flagComplianceReview('match potencial em screening (PEP/sanções)'); this._save(op); }
    approveCompliance(id) { var op = this._load_(id); op.approveCompliance('scr-manual-' + rnd()); this._save(op); }
    rejectCompliance(id) { var op = this._load_(id); op.rejectCompliance('reprovado na revisão manual'); this._save(op); }
    expireQuote(id) { var op = this._load_(id); op.expireQuote(); this._save(op); }
    failConversion(id) { var op = this._load_(id); op.failConversion('exchange sem liquidez para o par'); this._save(op); }

    injectLostEvent(id) {
      var op = this._load_(id);
      if (op.state !== State.COMPLIANCE_APPROVED || op.channel !== CHANNEL.FIAT) throw new DomainError('Só dá para "perder" a conversão a partir de COMPLIANCE_APPROVED no trilho FIAT.');
      var usdcOut = Math.round(((op.net / scaleOf('BRL')) / round2(op.quotedRate * 1.004)) * scaleOf('USDC'));
      this._mirror({ type: 'conversion.executed', aggregate_id: id, payload: { net_brl: op.net, usdc_out: usdcOut } });
      this._persist();
    }

    listOperations() {
      var seen = {}, ids = [];
      this.events.forEach(function (e) { if (!seen[e.aggregate_id]) { seen[e.aggregate_id] = true; ids.push(e.aggregate_id); } });
      var self = this;
      return ids.map(function (id) {
        var stream = self._streamFor(id), op = FxOperation.reconstitute(id, stream);
        return { id: op.id, state: op.state, channel: op.channel, gross: op.gross, currency: op.entryCurrency,
          beneficiary: op.beneficiary, terminal: TERMINAL.has(op.state), events: stream.length,
          slippageAlert: stream.some(function (e) { return e.type === 'conversion.executed' && e.payload.slippage_alert; }),
          updatedAt: stream[stream.length - 1].occurred_at };
      }).reverse();
    }

    getOperation(id) {
      var stream = this._streamFor(id), op = FxOperation.reconstitute(id, stream);
      var ledger = new Ledger(), conversion = null;
      stream.forEach(function (e) { ledger.project(e); if (e.type === 'conversion.executed') conversion = e.payload; });
      return {
        id: op.id, state: op.state, terminal: TERMINAL.has(op.state), channel: op.channel, entryCurrency: op.entryCurrency,
        gross: op.gross, fee: op.fee, iof: op.iof, net: op.net, quotedRate: op.quotedRate, expiresAt: op.expiresAt,
        usdcOut: op.usdcOut, usdOut: op.usdOut, estimatedUsd: this._estimatedUsd(op),
        beneficiary: op.beneficiary, conversion: conversion, events: stream, ledger: ledger.nonZero(), trialBalance: ledger.trialBalance(),
      };
    }

    notifications() {
      var out = [];
      this.events.forEach(function (e) {
        var n = notificationFor(e);
        if (n) { n.seq = e.seq; n.at = e.occurred_at; out.push(n); }
      });
      return out.reverse();
    }

    webhookStats() {
      return { delivered: this.whkDelivered || 0, processed: Object.keys(this.webhooks).length };
    }
    _estimatedUsd(op) {
      if (op.usdOut != null) return op.usdOut;
      if (op.channel === CHANNEL.CRYPTO) return Math.floor(op.net / (scaleOf('USDC') / scaleOf('USD')));
      return Math.round(op.net / op.quotedRate);
    }

    globalLedger() { var l = new Ledger(); this.events.forEach(function (e) { l.project(e); }); return { balances: l.nonZero(), trialBalance: l.trialBalance() }; }

    // Reconciliação operação a operação: aponta QUAL operação divergiu, não só a conta.
    reconcile() {
      var self = this, out = [], ids = [], seen = {};
      this.events.forEach(function (e) { if (!seen[e.aggregate_id]) { seen[e.aggregate_id] = true; ids.push(e.aggregate_id); } });
      ids.forEach(function (id) {
        var l = new Ledger();
        self._streamFor(id).forEach(function (e) { l.project(e); });
        Object.keys(RECONCILED_ACCOUNTS).forEach(function (acc) {
          var cur = RECONCILED_ACCOUNTS[acc];
          var book = l.balance(acc);
          var real = (self.providers[id] && self.providers[id][acc]) ? self.providers[id][acc].minor : 0;
          if (book === 0 && real === 0) return;
          out.push({ op: id, account: acc, currency: cur, ledger: book, provider: real, diff: real - book, ok: real - book === 0 });
        });
      });
      return out;
    }

    providerStatements() {
      var provs = this.providers, agg = {};
      Object.keys(provs).forEach(function (op) {
        Object.keys(provs[op]).forEach(function (acc) {
          var e = provs[op][acc];
          if (!agg[acc]) agg[acc] = { minor: 0, currency: e.currency };
          agg[acc].minor += e.minor;
        });
      });
      return Object.keys(agg).filter(function (k) { return agg[k].minor !== 0; })
        .map(function (k) { return { account: k, minor: agg[k].minor, currency: agg[k].currency }; });
    }

    reset() { this.events = []; this.providers = {}; this.webhooks = {}; this.counter = 1000; this.whkDelivered = 0; this._persist(); }
  }

  // ─────────────── helpers ───────────────
  function rnd() { return Math.floor(Math.random() * 0xffff).toString(16); }
  function round2(x) { return Math.round(x * 100) / 100; }
  function readJson(s, k, fb) { try { var v = s.getItem(k); return v == null ? fb : JSON.parse(v); } catch (e) { return fb; } }
  function memoryStorage() { var m = {}; return { getItem: function (k) { return k in m ? m[k] : null; }, setItem: function (k, v) { m[k] = v; }, removeItem: function (k) { delete m[k]; } }; }

  var SquadFX = { Engine: Engine, FxOperation: FxOperation, Ledger: Ledger, State: State, TERMINAL: TERMINAL, CHANNEL: CHANNEL, CURRENCIES: CURRENCIES, DomainError: DomainError, ConcurrencyError: ConcurrencyError, formatMoney: formatMoney, memoryStorage: memoryStorage, QUOTE_TTL_SECONDS: QUOTE_TTL_SECONDS, IOF_BPS: IOF_BPS };
  if (typeof module !== 'undefined' && module.exports) module.exports = SquadFX;
  else global.SquadFX = SquadFX;
})(typeof window !== 'undefined' ? window : globalThis);
