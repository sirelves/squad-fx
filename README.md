# Squad FX

> Núcleo de câmbio **BRL → USD via stablecoin** (banco → exchange → provedor de
> liquidez) construído para a vaga **Squad FX / He4rt** — com **event sourcing,
> state machine, ledger de dupla entrada, saga de compensação, webhooks
> idempotentes e reconciliação por operação**.

Monorepo em duas camadas. A regra de negócio vive **uma vez** no domínio
framework-agnóstico e é **reusada como pacote** pela camada Laravel de produção —
sem cópia de lógica, sem reescrita.

```
squad-fx/
├── domain/     # SquadFX\*  — PHP 8 puro, zero dependência. O motor + a prova (roda sem Docker).
└── laravel/    # App Laravel 13 — Postgres 16 + Redis 7 + Horizon + Saloon. A borda de produção.
```

O domínio é publicado como `he4rt/squad-fx-domain` e consumido pela camada
Laravel via **Composer path repository** (`../domain`, `symlink: false`). O que o
`domain/` prova "no papel de motor", o `laravel/` prova rodando na stack real da
vaga.

## As duas camadas

| | `domain/` | `laravel/` |
|---|---|---|
| **O quê** | Núcleo de câmbio + provas executáveis | App HTTP de produção |
| **Stack** | PHP 8 puro, JS vanilla, SQLite | Laravel 13, PostgreSQL 16, Redis 7, Horizon, Saloon |
| **Roda com** | `php -S` (sem build) | `docker compose up` |
| **Testes** | 20 Pest · Pint · PHPStan | 11 Pest (contra Postgres real) · Pint · PHPStan |
| **Papel** | Onde a lógica mora | Onde a lógica ganha borda (HTTP, Eloquent, filas, integração) |

Detalhes de cada uma: [`domain/README.md`](domain/README.md) ·
[`laravel/README.md`](laravel/README.md).

## Rodar

```bash
# Domínio — sem instalar nada
cd domain && php -S 127.0.0.1:8000 -t public public/router.php   # http://127.0.0.1:8000

# Laravel — stack completa da vaga
cd laravel && docker compose up --build                          # http://localhost:8080
```

## Verificar (as duas camadas)

```bash
cd domain  && composer install && composer test && composer test:pint && composer phpstan
cd laravel && composer install && composer check   # pint + phpstan + pest (precisa de pgsql/redis de pé)
```

A CI (`.github/workflows/ci.yml`) roda exatamente isso: o domínio isolado e a
camada Laravel com serviços Postgres + Redis.

## Por que dois pacotes e não um

O ponto técnico da vaga é que o núcleo é **agnóstico**. Deixá-lo em um pacote
próprio, sem `Illuminate\*` em lugar nenhum, e fazer o Laravel consumi-lo como
dependência é a prova de que "agnóstico" não é adjetivo de slide — o mesmo código
que roda em `php -S` roda dentro do Horizon sem uma linha reescrita.
