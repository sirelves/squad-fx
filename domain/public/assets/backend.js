/**
 * Adaptadores de backend. A UI fala com uma interface assíncrona única; só a
 * fonte de dados muda:
 *   - LocalBackend: motor de domínio JS rodando no navegador (localStorage).
 *   - HttpBackend:  a API PHP real (fetch para /api), mesma modelagem, SQLite.
 *
 * O mesmo painel serve os dois mundos — é o que permite um link clicável (Local)
 * e um sistema de verdade (Http) sem duplicar a interface.
 */
(function (global) {
  'use strict';

  function safeStorage() {
    // localStorage pode não existir ou lançar em iframes sandbox; cai para memória.
    try {
      var t = '__sqfx__';
      localStorage.setItem(t, '1');
      localStorage.removeItem(t);
      return localStorage;
    } catch (e) {
      return global.SquadFX.memoryStorage();
    }
  }

  class LocalBackend {
    constructor() {
      this.engine = new global.SquadFX.Engine(safeStorage());
      this.mode = 'LOCAL';
    }
    async createOperation(g, r, f, b, ch) { return this.engine.createOperation(g, r, f, b, ch); }
    async listOperations() { return this.engine.listOperations(); }
    async getOperation(id) { return this.engine.getOperation(id); }
    async advance(id) { return this.engine.advance(id); }
    async advanceWebhook(provider, eventId, id) { return this.engine.ingestWebhook(eventId, provider, id); }
    async flagReview(id) { return this.engine.flagReview(id); }
    async approveCompliance(id) { return this.engine.approveCompliance(id); }
    async rejectCompliance(id) { return this.engine.rejectCompliance(id); }
    async expireQuote(id) { return this.engine.expireQuote(id); }
    async failConversion(id) { return this.engine.failConversion(id); }
    async convertHighSlippage(id) { return this.engine.convertHighSlippage(id); }
    async injectLostEvent(id) { return this.engine.injectLostEvent(id); }
    async globalLedger() { return this.engine.globalLedger(); }
    async reconcile() { return this.engine.reconcile(); }
    async providerStatements() { return this.engine.providerStatements(); }
    async notifications() { return this.engine.notifications(); }
    async webhookStats() { return this.engine.webhookStats(); }
    async reset() { return this.engine.reset(); }
  }

  class HttpBackend {
    constructor(base) { this.base = base || '/api'; this.mode = 'API'; }
    async _req(method, path, body) {
      const res = await fetch(this.base + path, {
        method: method,
        headers: body ? { 'Content-Type': 'application/json' } : undefined,
        body: body ? JSON.stringify(body) : undefined,
      });
      const text = await res.text();
      const data = text ? JSON.parse(text) : null;
      if (!res.ok) throw new Error((data && data.error) || ('HTTP ' + res.status));
      return data;
    }
    async createOperation(g, r, f, b, ch) { return (await this._req('POST', '/operations', { gross: g, rate: r, fee_bps: f, beneficiary: b, channel: ch })).id; }
    async listOperations() { return this._req('GET', '/operations'); }
    async getOperation(id) { return this._req('GET', '/operations/' + id); }
    async advance(id) { return this._req('POST', '/operations/' + id + '/advance'); }
    async advanceWebhook(provider, eventId, id) { return this._req('POST', '/webhooks/' + provider, { op_id: id, event_id: eventId }); }
    async flagReview(id) { return this._req('POST', '/operations/' + id + '/review'); }
    async approveCompliance(id) { return this._req('POST', '/operations/' + id + '/compliance/approve'); }
    async rejectCompliance(id) { return this._req('POST', '/operations/' + id + '/compliance/reject'); }
    async expireQuote(id) { return this._req('POST', '/operations/' + id + '/expire'); }
    async failConversion(id) { return this._req('POST', '/operations/' + id + '/fail-conversion'); }
    async convertHighSlippage(id) { return this._req('POST', '/operations/' + id + '/slippage'); }
    async injectLostEvent(id) { return this._req('POST', '/operations/' + id + '/inject-lost-event'); }
    async globalLedger() { return this._req('GET', '/ledger'); }
    async reconcile() { return this._req('POST', '/reconcile'); }
    async providerStatements() { return this._req('GET', '/providers'); }
    async notifications() { return this._req('GET', '/notifications'); }
    async webhookStats() { return this._req('GET', '/webhook-stats'); }
    async reset() { return this._req('POST', '/reset'); }
  }

  global.SquadFXBackend = { LocalBackend, HttpBackend };
})(typeof window !== 'undefined' ? window : globalThis);
