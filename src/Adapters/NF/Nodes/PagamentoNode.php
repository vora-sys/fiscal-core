<?php

namespace sabbajohn\FiscalCore\Adapters\NF\Nodes;

use sabbajohn\FiscalCore\Adapters\NF\Core\NotaNodeInterface;
use sabbajohn\FiscalCore\Adapters\NF\DTO\PagamentosDTO;
use NFePHP\NFe\Make;

/**
 * Node para tag <pag> (Formas de Pagamento)
 * Usado principalmente em NFCe
 */
class PagamentoNode implements NotaNodeInterface
{
    public function __construct(private readonly PagamentosDTO $pagamentos) {}

    public function addToMake(Make $make): void
    {
        $make->tagpag((object) [
            'vTroco' => $this->pagamentos->troco === null
                ? null
                : number_format($this->pagamentos->troco, 2, '.', ''),
        ]);

        foreach ($this->pagamentos->formas as $pag) {
            $data = (object) [
                'indPag' => $pag->indPag ?? '0',
                'tPag' => $pag->tPag,
                'vPag' => number_format($pag->vPag, 2, '.', ''),
            ];

            if ($pag->xPag) {
                $data->xPag = $pag->xPag;
            }

            // Dados do cartão (se houver)
            if ($pag->tpIntegra) {
                $data->tpIntegra = $pag->tpIntegra;
            }

            if ($pag->cnpj) {
                $data->CNPJ = $pag->cnpj;
            }

            if ($pag->tBand) {
                $data->tBand = $pag->tBand;
            }

            if ($pag->cAut !== null && $pag->cAut !== '') {
                $data->cAut = $pag->cAut;
            }

            $detPag = $make->tagdetPag($data);

            // NFePHP usa empty() para cAut e descarta a string válida "0".
            if ($pag->cAut === '0') {
                $card = $detPag->getElementsByTagName('card')->item(0);

                if ($card instanceof \DOMElement && $card->getElementsByTagName('cAut')->length === 0) {
                    $authorization = $detPag->ownerDocument->createElement('cAut');
                    $authorization->appendChild($detPag->ownerDocument->createTextNode($pag->cAut));
                    $card->appendChild($authorization);
                }
            }
        }
    }

    public function validate(): bool
    {
        if ($this->pagamentos->troco !== null && $this->pagamentos->troco < 0) {
            throw new \InvalidArgumentException('Valor do troco deve ser maior ou igual a zero');
        }

        if (empty($this->pagamentos->formas)) {
            throw new \InvalidArgumentException('Pelo menos uma forma de pagamento é obrigatória');
        }

        $codes = array_map(static fn ($pag) => $pag->tPag, $this->pagamentos->formas);
        if ((in_array('90', $codes, true) && count($codes) !== 1)
            || count(array_filter($codes, static fn ($code) => $code === '91')) > 1) {
            throw new \InvalidArgumentException('Sem pagamento deve ser exclusivo e pagamento posterior deve aparecer somente uma vez');
        }
        if (array_intersect(['90', '91'], $codes) && ($this->pagamentos->troco ?? 0) != 0.0) {
            throw new \InvalidArgumentException('Sem pagamento/pagamento posterior não permite troco');
        }

        foreach ($this->pagamentos->formas as $pag) {
            if (empty($pag->tPag)) {
                throw new \InvalidArgumentException('Tipo de pagamento é obrigatório');
            }

            if ($pag->indPag !== null && ! in_array($pag->indPag, ['0', '1'], true)) {
                throw new \InvalidArgumentException('Indicador do pagamento deve ser 0 (à vista) ou 1 (a prazo)');
            }

            // NT 2025.001 v1.03, YA03-30: 90/91 exigem vPag zero.
            if ((in_array($pag->tPag, ['90', '91'], true) && $pag->vPag != 0.0)
                || (! in_array($pag->tPag, ['90', '91'], true) && $pag->vPag <= 0)) {
                throw new \InvalidArgumentException('Sem pagamento/pagamento posterior exigem valor zero; demais pagamentos exigem valor positivo');
            }

            if ($pag->tPag === '99' && ($pag->xPag === null || mb_strlen($pag->xPag) < 2 || mb_strlen($pag->xPag) > 60)) {
                throw new \InvalidArgumentException("Descrição do pagamento 'Outros' deve possuir entre 2 e 60 caracteres");
            }
        }

        return true;
    }

    public function getNodeType(): string
    {
        return 'pagamento';
    }
}
