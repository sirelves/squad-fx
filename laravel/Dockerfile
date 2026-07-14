# Imagem enxuta para rodar o app e o worker do Horizon.
# Base Debian slim: libpq para Postgres, pcntl/posix para o Horizon.
# Redis via predis (PHP puro) — sem extensão nativa. Composer não é necessário
# em runtime: o vendor é auto-contido (path repo por cópia) e vai por bind-mount.
FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql pcntl \
    && apt-get purge -y --auto-remove libpq-dev \
    && apt-get install -y --no-install-recommends libpq5 \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
