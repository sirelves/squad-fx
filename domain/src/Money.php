<?php

declare(strict_types=1);

namespace SquadFX;

use DomainException;

/**
 * Value object de dinheiro. Imutável, inteiro, com moeda embutida.
 *
 * Toda aritmética é sobre inteiros na menor unidade — zero ponto flutuante
 * atravessa a fronteira do domínio. Operar duas moedas diferentes é um erro
 * de programação e estoura na hora (assertSameCurrency), não silenciosamente.
 */
final readonly class Money
{
    public function __construct(
        public int $minor,
        public Currency $currency,
    ) {}

    public function __toString(): string
    {
        return $this->format();
    }

    public static function of(int $minor, Currency $currency): self
    {
        return new self($minor, $currency);
    }

    /** Fábrica a partir de valor "humano" (ex.: 5000.00). Só para setup/testes. */
    public static function fromDecimal(int|float|string $amount, Currency $currency): self
    {
        // round meio-para-cima na menor unidade — determinístico e auditável.
        $minor = (int) round(((float) $amount) * $currency->scale());

        return new self($minor, $currency);
    }

    public static function zero(Currency $currency): self
    {
        return new self(0, $currency);
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor - $other->minor, $this->currency);
    }

    public function negate(): self
    {
        return new self(-$this->minor, $this->currency);
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function isPositive(): bool
    {
        return $this->minor > 0;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->minor === $other->minor;
    }

    public function format(): string
    {
        return $this->currency->format($this->minor);
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new DomainException(
                "Operação entre moedas diferentes: {$this->currency->value} vs {$other->currency->value}"
            );
        }
    }
}
