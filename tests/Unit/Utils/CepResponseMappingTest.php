<?php

declare(strict_types=1);

namespace Tests\Unit\Utils;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Adapters\BrasilAPIAdapter;
use sabbajohn\FiscalCore\Facade\UtilsFacade;

final class CepResponseMappingTest extends TestCase
{
    private function adapter(array $fields): BrasilAPIAdapter
    {
        return new class($fields) extends BrasilAPIAdapter
        {
            public array $calls = [];

            public function __construct(private readonly array $fields) {}

            public function consultarCEP(string $cep): array
            {
                $this->calls[] = $cep;

                return $this->fields + ['cep' => '66065112', 'street' => 'Rua Sintetica',
                    'neighborhood' => 'Bairro Sintetico', 'city' => 'Belem', 'state' => 'PA'];
            }
        };
    }

    public static function validCodes(): array
    {
        return [
            'objeto documentado' => [['ibge' => ['city' => '1501402', 'state' => '15']], '1501402'],
            'escalar legado' => [['ibge' => '1501402'], '1501402'],
            'inteiro legado' => [['ibge' => 1501402], '1501402'],
            'alias city ibge' => [['city_ibge' => '1501402'], '1501402'],
            'sem municipio' => [['ibge' => ['city' => null, 'state' => '15']], ''],
            'somente estado' => [['ibge' => ['state' => '15']], ''],
            'sem ibge' => [[], ''],
            'ibge nulo' => [['ibge' => null], ''],
        ];
    }

    #[DataProvider('validCodes')]
    public function test_normaliza_contrato_atual_e_legado_sem_inventar_municipio(array $fields, string $expected): void
    {
        $adapter = $this->adapter($fields);
        $response = (new UtilsFacade($adapter))->consultarCEP('66065112');
        self::assertTrue($response->isSuccess());
        self::assertSame($expected, $response->getData('ibge'));
        self::assertSame('Bairro Sintetico', $response->getData('bairro'));
        self::assertSame('Rua Sintetica', $response->getData('logradouro'));
        self::assertSame('Belem', $response->getData('localidade'));
        self::assertSame('PA', $response->getData('uf'));
        self::assertSame(['66065112'], $adapter->calls);
    }

    public static function invalidCodes(): array
    {
        return [
            'objeto malformado' => [['city' => ['code' => '1501402']]],
            'booleano' => [true],
            'float' => [1501402.0],
            'codigo UF nao e municipio' => ['15'],
            'texto arbitrario' => ['Array'],
            'pontuacao' => ['1501.402'],
        ];
    }

    #[DataProvider('invalidCodes')]
    public function test_resposta_invalida_nao_vira_codigo_fiscal_ou_array_convertido(mixed $ibge): void
    {
        $response = (new UtilsFacade($this->adapter(['ibge' => $ibge])))->consultarCEP('66065112');
        self::assertFalse($response->isSuccess());
        self::assertStringContainsString('IBGE municipal invalido', $response->getError());
    }
}
