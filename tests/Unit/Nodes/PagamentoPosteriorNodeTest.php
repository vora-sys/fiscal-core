<?php

namespace Tests\Unit\Nodes;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Adapters\NF\DTO\PagamentoDTO;
use sabbajohn\FiscalCore\Adapters\NF\DTO\PagamentosDTO;
use sabbajohn\FiscalCore\Adapters\NF\Nodes\PagamentoNode;

class PagamentoPosteriorNodeTest extends TestCase
{
    public function test_cobranca_futura_preserva_valor_zero_sem_fingir_recebimento(): void
    {
        $node = new PagamentoNode(PagamentosDTO::fromFormas([new PagamentoDTO(tPag: '91', vPag: 0.0, indPag: '1')], 0.0));
        self::assertTrue($node->validate());
    }

    #[DataProvider('pagamentosInvalidos')]
    public function test_recusa_valor_ficticio_troco_ou_combinacao_incompativel(array $formas, ?float $troco): void
    {
        $node = new PagamentoNode(PagamentosDTO::fromFormas(array_map(fn ($p) => new PagamentoDTO(tPag: $p[0], vPag: $p[1]), $formas), $troco));
        $this->expectException(InvalidArgumentException::class);
        $node->validate();
    }

    public static function pagamentosInvalidos(): array
    {
        return [
            'posterior com recebimento' => [[['91', 100.0]], null],
            'sem pagamento com recebimento' => [[['90', 100.0]], null],
            'posterior com troco' => [[['91', 0.0]], 1.0],
            'posterior duplicado' => [[['91', 0.0], ['91', 0.0]], null],
            'sem pagamento misturado' => [[['90', 0.0], ['01', 100.0]], null],
        ];
    }
}
