<?php

declare(strict_types=1);

namespace SquadFX;

use const PHP_EOL;
use const PHP_SAPI;
use const STDOUT;
use const STR_PAD_LEFT;

/**
 * Helpers de saída para o terminal. Só apresentação — nenhuma regra de domínio.
 * ANSI é desligado automaticamente quando a saída não é um TTY (pipe/arquivo).
 */
final class Cli
{
    private static ?bool $color = null;

    public static function dim(string $s): string
    {
        return self::c($s, '2');
    }

    public static function bold(string $s): string
    {
        return self::c($s, '1');
    }

    public static function amber(string $s): string
    {
        return self::c($s, '38;5;214');
    }

    public static function teal(string $s): string
    {
        return self::c($s, '38;5;44');
    }

    public static function purple(string $s): string
    {
        return self::c($s, '38;5;135');
    }

    public static function green(string $s): string
    {
        return self::c($s, '38;5;42');
    }

    public static function red(string $s): string
    {
        return self::c($s, '38;5;203');
    }

    public static function line(string $s = ''): void
    {
        echo $s.PHP_EOL;
    }

    public static function banner(string $title): void
    {
        $bar = str_repeat('─', 70);
        self::line();
        self::line(self::amber($bar));
        self::line(self::amber('  '.$title));
        self::line(self::amber($bar));
    }

    public static function scenario(string $n, string $title): void
    {
        self::line();
        self::line(self::bold(self::purple("┏━ Cenário {$n} ")).self::bold($title));
    }

    public static function step(string $s): void
    {
        self::line(self::dim('┃  ').$s);
    }

    public static function event(Event $e): void
    {
        $seq = mb_str_pad((string) $e->sequence, 2, '0', STR_PAD_LEFT);
        $v = 'v'.$e->aggregateVersion;
        self::line(
            self::dim('┃  ').self::dim("#{$seq} {$e->occurredAt} ")
            .self::teal(mb_str_pad($e->type, 24))
            .self::dim(" {$e->aggregateId} {$v}")
        );
    }

    public static function ok(string $s): void
    {
        self::line(self::dim('┃  ').self::green('✓ ').$s);
    }

    public static function fail(string $s): void
    {
        self::line(self::dim('┃  ').self::red('✗ ').$s);
    }

    public static function kv(string $key, string $value): void
    {
        $pad = max(0, 26 - mb_strlen($key));
        self::line(self::dim('┃  ').self::dim($key.str_repeat(' ', $pad)).' '.$value);
    }

    private static function color(): bool
    {
        return self::$color ??= (PHP_SAPI === 'cli' && stream_isatty(STDOUT) && getenv('NO_COLOR') === false);
    }

    private static function c(string $text, string $code): string
    {
        return self::color() ? "\033[{$code}m{$text}\033[0m" : $text;
    }
}
