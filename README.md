# Squad FX

[![CI](https://github.com/sirelves/squad-fx/actions/workflows/ci.yml/badge.svg)](https://github.com/sirelves/squad-fx/actions/workflows/ci.yml)
![PHP](https://img.shields.io/badge/PHP-8.4-777BB4)
![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-16-4169E1)
![Redis](https://img.shields.io/badge/Redis-7-DC382D)
![Tests](https://img.shields.io/badge/tests-31%20green-2ea44f)

> Núcleo de câmbio **BRL → USD via stablecoin** (banco → exchange → provedor de
> liquidez) para a vaga **Squad FX / He4rt** — **event sourcing, state machine,
> ledger de dupla entrada, saga de compensação, webhooks idempotentes e
> reconciliação por operação**. Não é slide nem CRUD: é o motor da operação, e
> ele **roda**.

![Console de operações](domain/docs/artifact.png)

---

## O problema

Mover dinheiro entre trilhos (PIX em BRL, stablecoin on-chain, USD off-ramp)
atravessa **três provedores externos** e assíncronos: banco, exchange e provedor
de liquidez. Cada um confirma no seu tempo, por webhook, e pode falhar no meio.
As perguntas difíceis não são de tela — são de **integridade do dinheiro**:

- Como garantir que reprocessar um webhook **não credita duas vezes**?
- Se a exchange executa a conversão mas o webhook se perde, como você **descobre
  o dinheiro no limbo** antes do cliente?
- Quando a liquidação falha no passo 5, como **desfazer** os 4 passos anteriores
  sem deixar o ledger torto?
- Como saber, a qualquer instante, que **cada centavo que entrou tem contrapartida
  na saída**?

Este repositório responde cada uma com código executável, não com prosa.

## Monorepo — regra de negócio escrita uma vez

```
squad-fx/
├── domain/     SquadFX\*  — PHP 8 puro, zero dependência. O motor + a prova (roda sem Docker).
└── laravel/    App Laravel 13 — Postgres 16 + Redis 7 + Horizon + Saloon. A borda de produção.
```

O núcleo (`SquadFX\*`) **não conhece Laravel** — nenhum `Illuminate\*`, nenhum
framework. É publicado como pacote `he4rt/squad-fx-domain` e consumido pela camada
Laravel via **Composer path repository** (`../domain`, `symlink: false`). O mesmo
código que roda em `php -S` roda dentro do Horizon **sem uma linha reescrita** —
essa é a prova de que "agnóstico" não é adjetivo de slide.

| | `domain/` | `laravel/` |
|---|---|---|
| **Papel** | Onde a lógica mora | Onde a lógica ganha borda (HTTP, Eloquent, filas, integração) |
| **Stack** | PHP 8 puro, JS vanilla, SQLite | Laravel 13, PostgreSQL 16, Redis 7, Horizon, Saloon |
| **Roda com** | `php -S` (sem build, sem Docker) | `docker compose up` |
| **Testes** | 20 Pest · Pint · PHPStan | 11 Pest (contra Postgres real) · Pint · PHPStan |

Deep-dive de cada camada: [`domain/README.md`](domain/README.md) ·
[`laravel/README.md`](laravel/README.md).

---

## Features (cobre cada ponto da spec)

- **Pipeline de 6 etapas** — cotação → depósito → compliance → conversão →
  liquidação → payout, com **reconciliação** como fecho.
- **Dois trilhos de entrada** — `FIAT` (PIX em BRL) e `CRYPTO` (stablecoin
  on-chain, que **pula a conversão**).
- **Event sourcing** — todo estado é derivado de um log append-only de eventos
  (`quote.created`, `deposit.confirmed`, `conversion.executed`…). O log é a fonte
  da verdade; o estado é uma projeção.
- **State machine** — transições ilegais são **impossíveis**, não só validadas:
  não dá para liquidar sem converter.
- **Ledger de dupla entrada** — cada movimento é dois lançamentos que somam zero;
  o **balancete fecha em zero por moeda** ou a operação está errada.
- **Webhook idempotente de verdade** — `UNIQUE(provider_event_id)`; reentregar é
  no-op. E a idempotência é por **estado do agregado**, não por flag: confirmar
  depósito só age se o estado ainda é `QUOTED`.
- **Saga de compensação** — os 3 desvios (falha de conversão, de liquidação, de
  payout) disparam **estorno** que desfaz os lançamentos anteriores.
- **Reconciliação por operação** — compara nosso ledger com o extrato de cada
  provedor, **isolando a operação divergente** em vez de só somar tudo global.
- **Compliance** com revisão manual (pausa + aprovar/reprovar/sancionar).
- **Slippage** com tolerância e alerta de risco quando o preço executa fora da
  janela travada.
- **Impostos** — IOF 0,38% na cotação FIAT, lançado em `tax_payable_brl`.
- **Regras de câmbio** — limites min/máx por operação e **janela de cotação de
  15 min** enforçada por tempo (`deposit.expired` / `quote.expired`).
- **Optimistic concurrency** — o event store versiona por agregado e barra
  escrita concorrente com `ConcurrencyConflict` (409).
- **Fila assíncrona** — webhook cai numa fila Redis e é processado por Horizon
  fora do request, com retry/backoff.

---

## Deep-dive técnico

### Domínio — os invariantes que não dá para quebrar

**Event sourcing + state machine.** O agregado `FxOperation` não tem setters. Ele
recebe comandos, valida contra o estado atual, e **emite eventos**; o estado é
reconstruído aplicando o log. Uma transição ilegal não é um `if` no controller —
ela simplesmente não existe no agregado.

```php
$op = FxOperation::quote(...);          // → quote.created
$op->confirmDeposit(...);               // só se estado == QUOTED
$op->approveCompliance(...);            // só se estado == DEPOSIT_CONFIRMED
$op->executeConversion(...);            // FIAT converte; CRYPTO já veio em USDC
// liquidar antes de converter? o método nem transita — o evento não nasce.
```

**Ledger de dupla entrada.** Todo evento financeiro vira **dois lançamentos** com
sinais opostos. A soma de todos os lançamentos, por moeda, tem que ser zero. Se
não fecha, o dinheiro sumiu (ou apareceu) — e isso é um bug detectável, não uma
surpresa no fim do mês.

**Idempotência por estado, não por flag.** O caminho clássico de bug em pagamento
é confiar num booleano `já_processado`. Aqui o job de confirmação de depósito
pergunta ao **agregado** se ele ainda está `QUOTED`; se já avançou, é no-op. Dois
webhooks, um efeito.

**Reconciliação por operação.** O ponto mais sutil: reconciliar o total global
esconde erro (um a mais numa op cancela um a menos em outra). A versão aqui
compara **por operação × por conta de custódia**, e sobe *aquela* operação para
investigação manual — não o sistema inteiro.

### Camada Laravel — a borda de produção

```
┌── HTTP (FxController) ──┐        ┌─ Redis ─┐      ┌─ Postgres ─────────────┐
│  POST /operations       │        │  fila   │      │ stored_events (jsonb)  │
│  POST …/webhooks  ──────┼─ Job ──▶ Horizon ─┼─────▶ provider_statements    │
│  POST …/advance         │        └─────────┘      │ webhook_inbox          │
│  POST /reconcile        │            │            └────────────────────────┘
└─────────────────────────┘   Saloon → banco (retry/backoff exponencial)
```

- **`EloquentEventStore implements SquadFX\EventStoreInterface`** — o núcleo define
  a interface; o Laravel implementa com Eloquent + `jsonb`, dentro de transação,
  com checagem de versão (optimistic lock) que lança `ConcurrencyConflict`.
- **Webhook → fila → Horizon.** O controller só valida e **despacha o job**; o
  processamento (registrar no inbox idempotente + confirmar depósito) roda
  assíncrono. `tries=5`, `backoff() = [2, 5, 10, 30]`.
- **Saloon** para o banco externo — conector com `tries=3`, backoff exponencial,
  retry só em 5xx/falha de conexão. `FakeBankGateway` em dev, `SaloonBankGateway`
  (HTTP real) em produção, trocáveis por env.
- **Exceptions → HTTP** — `OperationNotFound` → 404, `ConcurrencyConflict` → 409,
  `DomainException` → 422, no `bootstrap/app.php`.

---

## Galeria

**Reconciliação pegando divergência** — o botão "Perder evento" simula a exchange
executando a conversão *sem gravar o fato*. A reconciliação por provedor detecta
as duas contas que divergem e sobe a operação para investigação manual.

![Reconciliação](domain/docs/console-reconciliacao.png)

**Webhook idempotente (modo API + SQLite)** — "Reentregar webhook" dispara o mesmo
evento do provedor de novo; o `UNIQUE(provider_event_id)` absorve, e o ledger não
se mexe. Também as ações de compliance (aprovar / revisão / sancionar).

![Webhook idempotente](domain/docs/console-webhook.png)

**Slippage fora da janela** — conversão executada a 300 bps de um limite de 100 bps
gera alerta de risco e sinaliza a operação, sem travar o pipeline.

![Slippage](domain/docs/console-slippage.png)

---

## Rodar

```bash
# Domínio — sem instalar nada, sem Docker
cd domain && php -S 127.0.0.1:8000 -t public public/router.php   # http://127.0.0.1:8000

# Laravel — stack completa da vaga
cd laravel && docker compose up --build                          # http://localhost:8080
```

Uma operação ponta a ponta pela API Laravel:

```bash
# 1. cria a cotação
ID=$(curl -s -XPOST localhost:8080/api/operations \
  -H 'Content-Type: application/json' \
  -d '{"gross":500000,"rate":5.0,"fee_bps":200,"channel":"FIAT"}' | jq -r .id)

# 2. webhook do banco → cai na FILA → Horizon confirma o depósito (banco fake)
curl -s -XPOST localhost:8080/api/operations/$ID/webhooks -d '{"event_id":"e-1"}'

# 3. avança compliance → conversão → liquidação → payout
for i in 1 2 3 4; do curl -s -XPOST localhost:8080/api/operations/$ID/advance; done

# 4. reconcilia
curl -s -XPOST localhost:8080/api/reconcile | jq
```

## Verificar (as duas camadas)

```bash
cd domain  && composer install && composer test && composer test:pint && composer phpstan
cd laravel && composer install && composer check   # pint + phpstan + pest (precisa de pgsql/redis)
```

| Camada | Testes | Estilo | Análise estática |
|---|---|---|---|
| `domain/` | 20 Pest | Pint (preset He4rt) | PHPStan nível 7 |
| `laravel/` | 11 Pest (Postgres real) | Pint (preset He4rt) | PHPStan (Larastan) |

A [CI](.github/workflows/ci.yml) roda exatamente isso a cada push: o domínio
isolado e a camada Laravel com serviços **Postgres + Redis** de verdade.

---

## Por que dois pacotes e não um

O ponto técnico da vaga é que o núcleo é **agnóstico**. Deixá-lo num pacote
próprio — sem `Illuminate\*` em lugar nenhum — e fazer o Laravel consumi-lo como
dependência prova isso de forma verificável: se algum acoplamento a framework
vazasse para dentro do domínio, o pacote `domain/` **não compilaria sozinho** na
CI. Ele compila, testa e passa no PHPStan isolado. Logo, é agnóstico de fato.
