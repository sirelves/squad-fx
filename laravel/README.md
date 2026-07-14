# Squad FX — camada Laravel de produção

> App **Laravel 13** que veste o núcleo de câmbio (event sourcing / ledger /
> reconciliação) na stack real da vaga: **PostgreSQL 16 + Redis 7 + Horizon**,
> integração externa com **Saloon** (retry/backoff), fila assíncrona idempotente
> e testes **Pest** contra Postgres de verdade.

O domínio (`SquadFX\*`) é **reusado como pacote**, sem cópia de regra de negócio —
este projeto é só a borda: HTTP, Eloquent, filas e integrações. Provar que o
"agnóstico" vira Laravel de produção sem reescrever o núcleo é o ponto.

```
┌── HTTP (FxController) ──┐        ┌─ Redis ─┐      ┌─ Postgres ─────────────┐
│  POST /operations       │        │  fila   │      │ stored_events (jsonb)  │
│  POST …/webhooks  ──────┼─ Job ──▶ Horizon ─┼─────▶ provider_statements    │
│  POST …/advance         │        └─────────┘      │ webhook_inbox          │
│  POST /reconcile        │            │            └────────────────────────┘
└─────────────────────────┘   Saloon → banco (retry/backoff)
```

## Rodar tudo (Docker — stack da vaga)

```bash
docker compose up --build           # pgsql + redis + app + horizon
# app sobe migrado em http://localhost:8080
```

Fluxo de uma operação ponta a ponta:

```bash
# 1. cria a cotação
ID=$(curl -s -XPOST localhost:8080/api/operations \
  -H 'Content-Type: application/json' \
  -d '{"gross":500000,"rate":5.0,"fee_bps":200,"channel":"FIAT"}' | jq -r .id)

# 2. webhook do banco → cai na FILA → Horizon confirma o depósito (banco fake)
curl -s -XPOST localhost:8080/api/operations/$ID/webhooks -d '{"event_id":"e-1"}'

# 3. avança compliance → conversão → liquidação → payout → reconciliação
for i in 1 2 3 4 5; do curl -s -XPOST localhost:8080/api/operations/$ID/advance; done

# 4. estado + ledger fechando em zero
curl -s localhost:8080/api/operations/$ID | jq '{state, trialBalance}'

# 5. reconciliação por operação
curl -s -XPOST localhost:8080/api/reconcile | jq
```

Horizon (dashboard das filas): `http://localhost:8080/horizon`.

## Qualidade — mesmo toolchain do `heartdevs.com`

```bash
composer install
composer check         # pint --test + phpstan (larastan) + pest
```

| Ferramenta | Escopo | Estado |
|---|---|---|
| **Pint** | `pint.json` do heartdevs.com | ✅ passa |
| **PHPStan/larastan** | nível 6 + `checkImplicitMixed` sobre `app/` | ✅ 0 erros |
| **Pest** | 11 testes contra **Postgres real** | ✅ 11/11 |

Testes usam o banco `squadfx_test` (criado pelo init do container) com
`RefreshDatabase` — as migrations `jsonb`/`ON CONFLICT` são de Postgres, então
testamos no Postgres, não em SQLite.

## Decisões que valem a conversa

- **Domínio reusado, não recopiado.** `EloquentEventStore implements
  SquadFX\EventStoreInterface` — a única fronteira que muda é a infra. O agregado,
  o ledger e a máquina de estados são os mesmos do PoC.
- **Idempotência pelo ESTADO, não por flag.** O job confirma o depósito só se a
  operação está `QUOTED`. Assim reentrega do provedor **e** retry do job são
  seguros — nunca credita duas vezes. O `webhook_inbox` mede retries absorvidos.
- **Concorrência otimística no banco.** `append()` exige a versão esperada +
  `UNIQUE(aggregate_id, version)`. A corrida perde no INSERT, não numa checagem.
- **Integração externa isolada atrás de porta.** `BankGateway` com impl `Saloon`
  (retry/backoff só em 5xx/timeout) e `Fake` para dev/teste — troca por config.
- **Reconciliação por operação.** `provider_statements(account, op_id)` cruza com
  o ledger de cada operação: a divergência aponta QUAL operação ficou no limbo.

## Anatomia

| Camada | Arquivos |
|---|---|
| Event store | `app/EventSourcing/EloquentEventStore.php`, `app/Models/StoredEvent.php` |
| Serviço de aplicação | `app/Services/FxService.php` |
| Fila | `app/Jobs/ProcessProviderWebhook.php` (tries/backoff/timeout) |
| Integração | `app/Integrations/Bank/*` (Saloon connector/request/gateway + fake) |
| Ledger/infra | `app/Ledger/ProviderStatementStore.php`, `WebhookInbox.php` |
| HTTP | `app/Http/Controllers/FxController.php`, `routes/api.php` |
| Migrations | `database/migrations/2026_07_14_1000*` |
