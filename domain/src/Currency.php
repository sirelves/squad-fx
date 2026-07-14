<?php

declare(strict_types=1);

namespace SquadFX;

/**
 * Moeda com a sua escala (casas decimais). A escala é o que impede o clássico
 * bug de misturar centavos de BRL (2 casas) com a base-1e6 do USDC (6 casas).
 *
 * Regra de ouro: dinheiro NUNCA é float. Guardamos sempre a menor unidade
 * inteira (centavo, micro-USDC) e só formatamos para exibição.
 */
enum Currency: string
{
    case BRL = 'BRL';   // Real          — 2 casas (centavos)
    case USD = 'USD';   // Dólar         — 2 casas (cents)
    case USDC = 'USDC'; // Stablecoin    — 6 casas (padrão do contrato USDC)

    public function decimals(): int
    {
        return match ($this) {
            self::BRL, self::USD => 2,
            self::USDC => 6,
        };
    }

    public function scale(): int
    {
        return 10 ** $this->decimals();
    }

    public function format(int $minor): string
    {
        $value = $minor / $this->scale();
        $d = $this->decimals();

        return match ($this) {
            self::BRL => 'R$ '.number_format($value, $d, ',', '.'),
            self::USD => '$ '.number_format($value, $d, '.', ','),
            self::USDC => number_format($value, $d, '.', ',').' USDC',
        };
    }
}
