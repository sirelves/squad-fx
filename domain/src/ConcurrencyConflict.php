<?php

declare(strict_types=1);

namespace SquadFX;

use RuntimeException;

/**
 * Lançada quando dois writers tentam avançar o mesmo stream a partir da mesma
 * versão. É o mecanismo que impede escrita concorrente cega sobre uma operação.
 */
final class ConcurrencyConflict extends RuntimeException {}
