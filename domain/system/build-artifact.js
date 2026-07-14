/**
 * Gera o artifact single-file (sistema.html) inlinando engine + backend + ui + css,
 * bootando com o LocalBackend (motor de domínio no navegador, sem servidor).
 *
 *   node system/build-artifact.js
 */
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const A = (p) => fs.readFileSync(path.join(root, 'public', p), 'utf8');

const css = A('assets/styles.css');
const engine = A('assets/engine.js');
const backend = A('assets/backend.js');
const ui = A('assets/ui.js');

const intro = `
<div class="artifact-intro">
  <div class="ai-wrap">
    <div class="ai-eyebrow">He4rt · Squad FX — resposta técnica</div>
    <h1 class="ai-title">Console de operações de câmbio <span>BRL → USD</span></h1>
    <p class="ai-lead">
      Sistema <b>event-sourced</b> rodando <b>100% no seu navegador</b> — mesma modelagem
      (state machine, ledger de dupla entrada, saga de compensação, reconciliação) que roda
      contra uma <b>API PHP + SQLite</b> real no repositório. Dois trilhos de entrada
      (<b>FIAT/PIX</b> e <b>CRYPTO/on-chain</b>), confirmações por <b>webhook idempotente</b>,
      limites e janela de cotação. Clique <b>“Popular exemplo”</b> e dirija o pipeline: veja
      os eventos serem gravados, o ledger fechar em zero e a conciliação pegar divergências.
    </p>
  </div>
</div>`;

const introCss = `
.artifact-intro{ background:linear-gradient(180deg, rgba(245,158,11,.06), transparent); border-bottom:1px solid var(--border); }
.ai-wrap{ max-width:1100px; margin:0 auto; padding:34px 24px 26px; }
.ai-eyebrow{ font-family:var(--mono); font-size:11px; letter-spacing:.18em; text-transform:uppercase; color:var(--amber); margin-bottom:12px; }
.ai-title{ font-size:clamp(1.5rem,3.4vw,2.2rem); font-weight:700; letter-spacing:-.02em; margin:0 0 12px; }
.ai-title span{ color:var(--teal); }
.ai-lead{ max-width:70ch; color:var(--muted); font-size:15px; margin:0; }
.ai-lead b{ color:var(--text); font-weight:600; }`;

const html = `<title>Squad FX · Console de Operações</title>

${intro}
<div id="app"></div>

<style>
${css}
${introCss}
</style>

<script>
${engine}
</script>
<script>
${backend}
</script>
<script>
${ui}
</script>
<script>
  // Motor de domínio rodando no navegador (localStorage), auto-populado.
  SquadFXConsole.start(new SquadFXBackend.LocalBackend(), { autoSeed: true });
</script>
`;

fs.writeFileSync(path.join(root, 'sistema.html'), html);
console.log('sistema.html gerado — ' + (html.length / 1024).toFixed(1) + ' KB');
