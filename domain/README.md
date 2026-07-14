# Squad FX — núcleo de câmbio (sistema + prova)

> Resposta técnica à vaga **Squad FX / He4rt**: o núcleo do pipeline de câmbio
> **BRL → USD via stablecoin**, orquestrando banco, exchange e provedor de
> liquidez — com **event sourcing, state machine, ledger de dupla entrada, saga
> de compensação, webhooks idempotentes e reconciliação**.
>
> Não é slide nem CRUD. É o *motor* da operação, e ele **roda**.

Tudo em **PHP puro 8.2+ e JS vanilla, zero dependência** — sem `composer install`,
sem Docker, sem build. O domínio é framework-agnóstico; o README mapeia cada peça
para Laravel + Postgres no fim.

![console](docs/console-caminho-feliz.png)

## Cobre cada ponto da spec

- **6 etapas** do produto (cotação → depósito → compliance → conversão → liquidação → payout)
- **Dois trilhos de entrada**: `FIAT` (PIX em BRL) e `CRYPTO` (stablecoin on-chain, que **pula a conversão**)
- **Nomes de eventos** no padrão da spec: `quote.created`, `deposit.confirmed`, `conversion.executed`…
- **Webhook idempotente** de verdade no sistema live (`UNIQUE(provider_event_id)`) — reentregar é no-op;
  o painel mostra **entregas × processadas** (retries absorvidos)
- **Compliance** com revisão manual (pausa + aprovar/reprovar), **slippage** com alerta
- **Saga de compensação** (estorno) nos 3 desvios; **reconciliação** que pega "dinheiro no limbo"
- **Impostos**: **IOF 0,38%** na cotação FIAT, lançado em `tax_payable_brl` no ledger
- **Regras de câmbio**: limites min/máx por operação e **janela de cotação de 15 min**, enforçada por
  tempo — depósito fora do prazo vira `deposit.expired` (e `quote.expired` sem depósito)
- **Projeção de notificações**: read model derivado dos eventos (conciliação, slippage, estorno…)

---

## Três formas de ver

### 1. Sistema web real (API PHP + SQLite durável)

```bash
php -S 127.0.0.1:8000 -t public public/router.php
# abra http://127.0.0.1:8000
```

Painel de operações completo: crie uma operação, dirija o pipeline pelos botões,
veja os eventos serem gravados no SQLite, o ledger fechar em zero e a reconciliação
pegar divergências. Badge **API · SQLite** confirma que está no backend real.
Clique **“Popular exemplo”** para ver operações em vários estados.

### 2. Console navegável (mesma UI, motor de domínio em JS)

A **mesma interface** roda 100% no navegador, com o domínio portado para JS
(event sourcing em `localStorage`). É um link clicável — abre e opera, sem servidor.
Gerado por `node system/build-artifact.js` → `sistema.html`.

### 3. Prova de terminal (o núcleo, sem UI)

```bash
php demo.php
```

Oito cenários que são **asserções executáveis**: caminho feliz FIAT (ledger fecha
em zero, com IOF), idempotência, saga de estorno, transição inválida, reconciliação
pegando “dinheiro no limbo”, trilho CRYPTO, slippage acima da tolerância e janela de
cotação expirando o depósito tardio (`deposit.expired`). Se algum invariante quebra,
o programa **explode**.

**Testes do motor JS** (mesmos invariantes, via Node):

```bash
node system/engine.test.js
```

**Suíte Pest** (mesmo runner do `heartdevs.com`), sobre o domínio PHP — unidade
(Money, FxOperation, Ledger) e feature (FxApp completo em SQLite `:memory:`):

```bash
composer install   # traz o toolchain de dev
composer test       # vendor/bin/pest --compact
```

`demo.php` continua como prova de terminal narrativa; a suíte Pest é a rede de
regressão idiomática (asserções `expect()`), incluindo a reconciliação por operação.

---

## Qualidade — mesmo padrão do `heartdevs.com`

O domínio segue o toolchain da casa (o mesmo `pint.json` e o nível de PHPStan do
monorepo da He4rt). O núcleo (`src/`, exceto os adaptadores PDO) passa **limpo**:

```bash
composer install          # só para o toolchain de dev (o app roda sem deps)
composer check            # pint --test + phpstan + pest
# ou avulso:
composer pint             # formata no estilo do heartdevs.com
composer phpstan          # análise estática nível 7 + checkImplicitMixed
composer test             # suíte Pest
```

- **Pint** — preset `laravel` + as mesmas regras do `heartdevs.com` (strict types,
  imports globais, casts modernos, ordenação de membros).
- **PHPStan nível 7** (`checkImplicitMixed`) sobre o **domínio** — espelha o escopo
  `app/` de lá. Scripts de entrada (`demo.php`, `router.php`) e os adaptadores PDO
  puros ficam fora (`excludePaths`), pois em produção viram Eloquent/Postgres — o
  mesmo critério do `excludePaths` de infra do monorepo.
- **Pest** — suíte de unidade + feature (`tests/`), o mesmo runner de testes do
  `heartdevs.com` (não PHPUnit puro).

---

## O cenário que vale a conversa: reconciliação

A exchange executou a conversão **de verdade**, mas o processo caiu antes de gravar
o evento. Nosso ledger (derivado dos eventos) e o mundo real (extratos dos
provedores) **divergem** — e a rotina de reconciliação pega. É o pior caso de um
sistema de dinheiro: “converteu e esqueceu”.

A reconciliação é **operação a operação**: cruza o ledger de cada operação com o
extrato do provedor *daquela* operação (`provider_statements` com chave
`(conta, op_id)`). Assim a divergência não aponta só a conta — aponta **qual
operação** ficou no limbo, mesmo com dezenas correndo em paralelo no mesmo banco.

![reconciliação](docs/console-reconciliacao.png)

---

## Decisões que valem a conversa

- **Event sourcing só no núcleo.** Em fintech regulada o histórico *é* o produto:
  dá para responder “por que foi aprovada em março?” reproduzindo os fatos. No
  resto, CRUD boring — ES em tudo é over-engineering.
- **O estado é derivado, nunca gravado.** `apply()` é a única mutação e a *mesma*
  usada para reconstituir do log. Auditoria vira propriedade do tipo.
- **Dinheiro é inteiro, com moeda.** Menor unidade (centavo, micro-USDC), nunca
  float. Somar BRL com USDC estoura na hora.
- **Dupla entrada provada.** Toda partida soma zero por moeda, checado a cada
  evento. Ledger que não fecha é *exceção*, não alerta pra amanhã.
- **Saga, não transação distribuída.** Nenhum commit cobre banco + exchange +
  liquidez. O que desfaz é compensação — e é onde mora a engenharia.
- **Idempotência em duas camadas.** Dedupe por `provider_event_id` + a state
  machine barrando a transição repetida por baixo.

---

## Máquina de estados (feliz + desvios)

```mermaid
stateDiagram-v2
    [*] --> QUOTED: quote.created
    QUOTED --> DEPOSIT_CONFIRMED: deposit.confirmed
    QUOTED --> CANCELLED: quote.expired
    QUOTED --> CANCELLED: deposit.expired (fora da janela)
    DEPOSIT_CONFIRMED --> IN_REVIEW: compliance.review_required
    DEPOSIT_CONFIRMED --> COMPLIANCE_APPROVED: compliance.approved
    IN_REVIEW --> COMPLIANCE_APPROVED: compliance.approved
    DEPOSIT_CONFIRMED --> REFUNDING: compliance.rejected
    IN_REVIEW --> REFUNDING: compliance.rejected
    COMPLIANCE_APPROVED --> CONVERTED: conversion.executed (FIAT)
    COMPLIANCE_APPROVED --> SETTLED: settlement.completed (CRYPTO)
    COMPLIANCE_APPROVED --> REFUNDING: conversion.failed
    CONVERTED --> SETTLED: settlement.completed
    SETTLED --> PAID_OUT: payout.completed
    PAID_OUT --> RECONCILED: operation.reconciled
    REFUNDING --> REFUNDED: refund.completed
    RECONCILED --> [*]
    REFUNDED --> [*]
    CANCELLED --> [*]
```

---

## Anatomia

**Domínio** (`src/`, compartilhado por terminal e web):

| Arquivo | Papel |
|---|---|
| `Money` / `Currency` | Dinheiro inteiro, multi-moeda, multi-escala |
| `Event` / `EventStoreInterface` | Fato imutável + contrato do log |
| `EventStore` / `SqliteEventStore` | In-memory (demo) e durável em SQLite (web) |
| `FxOperation` | Agregado event-sourced: comandos, state machine, compensações |
| `OperationRepository` | Carrega dobrando o stream; salva com optimistic lock |
| `Ledger` | Projeção de dupla entrada; prova o balanço a cada evento |
| `ProviderStore` | Extratos “reais” dos provedores (caminho de escrita separado) |
| `WebhookLog` | Inbox idempotente em SQLite — `UNIQUE(provider_event_id)` |
| `FxApp` | Serviço de aplicação: orquestra domínio + stores, serializa JSON |

**Web** (`public/`):

| Arquivo | Papel |
|---|---|
| `router.php` | Front controller: estático + rotas `/api/*` |
| `index.html` | Painel servido pela API (backend HTTP) |
| `assets/engine.js` | Motor de domínio portado para JS (espelho do PHP) |
| `assets/backend.js` | Adaptadores `LocalBackend` (JS) e `HttpBackend` (API) |
| `assets/ui.js` / `styles.css` | O console — mesmo em ambos os modos |

**Terminal / testes** (`demo.php`, `system/`).

---

## Do POC para produção (Laravel + Postgres)

O domínio migra **sem reescrita** — só troca a infra nas bordas:

| Aqui | Produção |
|---|---|
| `SqliteEventStore` | Tabela `events` no Postgres, `UNIQUE(aggregate_id, version)` |
| Projeção ao ler | Transactional **outbox** + worker (Queue/Horizon) |
| `WebhookLog` (SQLite) | `webhook_inbox` no Postgres com `UNIQUE(provider_event_id)` |
| Simulador FIAT/CRYPTO | Provedor bancário (PIX) + confirmação on-chain reais |
| `router.php` | Rotas Laravel → controllers finos → command handlers |
| Simulador de provedores | Integrações reais (BaaS/PIX, exchange, liquidez, KYC) |
| Reconciliação sob demanda | Job agendado puxando extratos das APIs dos provedores |

Filas, jobs assíncronos, retries/timeouts e reconciliação agendada — o que a vaga
pede — já estão desenhados no modelo.
