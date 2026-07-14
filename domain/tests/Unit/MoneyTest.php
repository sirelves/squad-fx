<?php

declare(strict_types=1);

use SquadFX\Currency;
use SquadFX\Money;

it('guarda dinheiro como inteiro na menor unidade e formata', function () {
    $m = Money::of(500_000, Currency::BRL);

    expect($m->minor)->toBe(500_000)
        ->and($m->format())->toBe('R$ 5.000,00');
});

it('soma e subtrai dentro da mesma moeda', function () {
    $a = Money::of(100, Currency::BRL);

    expect($a->plus(Money::of(50, Currency::BRL))->minor)->toBe(150)
        ->and($a->minus(Money::of(30, Currency::BRL))->minor)->toBe(70);
});

it('estoura ao operar moedas diferentes', function () {
    Money::of(100, Currency::BRL)->plus(Money::of(100, Currency::USDC));
})->throws(DomainException::class);

it('respeita a escala de cada moeda (BRL 2 casas, USDC 6)', function () {
    expect(Currency::BRL->scale())->toBe(100)
        ->and(Currency::USDC->scale())->toBe(1_000_000);
});
