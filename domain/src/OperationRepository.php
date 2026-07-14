<?php

declare(strict_types=1);

namespace SquadFX;

use RuntimeException;

/**
 * Ponte entre o agregado e o event store. Carrega dobrando o stream;
 * salva anexando só os eventos novos, passando a versão esperada para o
 * controle de concorrência otimística.
 */
final class OperationRepository
{
    public function __construct(private EventStoreInterface $store) {}

    public function load(string $id): FxOperation
    {
        $history = $this->store->streamFor($id);
        if ($history === []) {
            throw new RuntimeException("Operação {$id} não existe.");
        }

        return FxOperation::reconstitute($id, $history);
    }

    public function save(FxOperation $op): void
    {
        $new = $op->pullUncommittedEvents();
        if ($new === []) {
            return;
        }

        // versão do stream ANTES dos eventos novos = âncora do optimistic lock.
        $expectedVersion = $op->version() - count($new);
        $this->store->append($op->id(), $expectedVersion, $new);
    }
}
