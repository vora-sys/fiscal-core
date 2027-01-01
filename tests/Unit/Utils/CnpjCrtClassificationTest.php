<?php

namespace Tests\Unit\Utils;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Support\CnpjCrtClassification;

final class CnpjCrtClassificationTest extends TestCase
{
    public function test_public_lookup_evidence_contract(): void
    {
        $observed = new DateTimeImmutable('2027-01-03T15:00:00-03:00');
        $fixtures = json_decode(file_get_contents(__DIR__.'/../../Fixtures/cnpj-crt-evidence.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixtures as $fixture) {
            $result = CnpjCrtClassification::fromLookup($fixture['source'], $observed);
            foreach (['crt', 'status', 'motivo'] as $key) {
                $this->assertSame($fixture[$key], $result[$key], $fixture['case'].': '.$key);
            }
            $this->assertSame($observed->format(DATE_ATOM), $result['observado_em']);
            $this->assertTrue($result['requer_confirmacao']);
            $this->assertSame($fixture['source']['_source'] ?? null, $result['fonte']);
            $this->assertSame($fixture['source']['atualizado_em'] ?? null, $result['fonte_atualizado_em']);
            $this->assertNotSame(2, $result['crt']);
            $this->assertArrayNotHasKey('regime_tributario', $result);
        }
    }

    public function test_boolean_strings_are_explicit_and_missing_remains_null(): void
    {
        $result = CnpjCrtClassification::fromLookup(['opcao_pelo_simples' => 'Não']);
        $this->assertFalse($result['optante_simples']);
        $this->assertNull($result['optante_mei']);
        $this->assertNull($result['crt']);
    }
}
