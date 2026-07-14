<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Operação de câmbio inexistente — mapeada para 404 na borda HTTP. */
final class OperationNotFound extends RuntimeException {}
