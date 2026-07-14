<?php

declare(strict_types=1);

namespace SquadFX;

/**
 * Rotina de reconciliação: cruza o extrato de cada provedor (mundo real) com o
 * saldo das contas de custódia no nosso ledger (nossos livros).
 *
 * diff = provedor − ledger:
 *   - diff = 0  → conciliado.
 *   - diff ≠ 0  → dinheiro no limbo. Alerta para investigação humana.
 *
 * É esta rotina que pega o pior caso de um sistema de dinheiro: a operação que
 * moveu valor no provedor mas cujo evento se perdeu no caminho.
 */
final class Reconciliation
{
    public function __construct(
        private Ledger $ledger,
        private Providers $providers,
    ) {}

    /**
     * @param  array<string, Currency>  $custodyAccounts  contas sob custódia a conciliar
     * @return list<array{account:string, ledger:Money, provider:Money, diff:Money, ok:bool}>
     */
    public function run(array $custodyAccounts): array
    {
        $findings = [];

        foreach ($custodyAccounts as $account => $currency) {
            $book = $this->ledger->balance($account, $currency);
            $real = $this->providers->statement($account, $currency);
            $diff = $real->minus($book);

            $findings[] = [
                'account' => $account,
                'ledger' => $book,
                'provider' => $real,
                'diff' => $diff,
                'ok' => $diff->isZero(),
            ];
        }

        return $findings;
    }
}
