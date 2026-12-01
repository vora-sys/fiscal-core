<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/Support/NFSeMunicipalContractFixture.php';

use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Support\NFSeMunicipalCatalog;
use sabbajohn\FiscalCore\Support\NFSeProviderResolver;
use Tests\Support\NFSeMunicipalContractFixture;

final class NFSeMunicipalContractFixtureTest extends TestCase
{
    protected function tearDown(): void
    {
        NFSeMunicipalContractFixture::reset();
        parent::tearDown();
    }

    public function test_catalogo_embarcado_preserva_roteamentos_publicados_e_exige_homologacao_separada(): void
    {
        $catalog = new NFSeMunicipalCatalog;
        foreach (['4208203' => 'nfse_nacional', '4203204' => 'SIMPLE', '4202008' => 'nfse_nacional', '4208302' => 'nfse_nacional', '4211306' => 'BETHA', '1303536' => 'nfse_nacional', '1303569' => 'nfse_nacional', '1502400' => 'nfse_nacional'] as $ibge => $family) {
            $row = $catalog->resolveMunicipio((string) $ibge);
            self::assertNotNull($row);
            self::assertSame($family, $row['provider_family_key']);
            self::assertFalse($row['homologado']);
        }
    }

    public function test_fixture_preserva_snapshot_anterior_restaura_catalogo_e_nao_reescreve_configuracao(): void
    {
        $path = dirname(__DIR__, 3).'/config/nfse/providers-catalog.json';
        $hash = hash_file('sha256', $path);
        $before = (new NFSeMunicipalCatalog)->resolveMunicipio('presidente-figueiredo');
        $resolver = new NFSeProviderResolver;
        $metadata = $resolver->buildMetadata('presidente-figueiredo');
        NFSeMunicipalContractFixture::forTest('test_resolve_presidente_figueiredo_by_slug');
        self::assertSame('ISSWEB_AM', (new NFSeMunicipalCatalog)->resolveMunicipio('presidente-figueiredo')['provider_family_key']);
        self::assertSame($metadata, $resolver->buildMetadata('presidente-figueiredo'));
        NFSeMunicipalContractFixture::reset();
        self::assertSame($before, (new NFSeMunicipalCatalog)->resolveMunicipio('presidente-figueiredo'));
        self::assertSame($hash, hash_file('sha256', $path));
    }
}
