<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NfseDpsConfiguration;
use sabbajohn\FiscalCore\Runtime\NfseDpsLayout;
use sabbajohn\FiscalCore\Runtime\NfseDpsPreparer;
use sabbajohn\FiscalCore\Runtime\NfsePreparedDps;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;

require_once __DIR__.'/../Support/TestCertificateFile.php';

final class NfseDpsPreparationTest extends TestCase
{
    private const ISSUER = '11222333000181';

    private const MUNICIPALITY = '3550308';

    public function test_offline_preview_and_signed_dps_preserve_the_identity_and_bytes(): void
    {
        $production = NfseDpsLayout::open('nt004-20260209');
        $restricted = NfseDpsLayout::open('nt009-restrita-20261124');
        self::assertSame($production->xmlVersion, $restricted->xmlVersion);
        self::assertNotSame($production->schemaHash, $restricted->schemaHash);

        $certificate = \TestCertificateFile::create('DPS teste isolado', cnpj: self::ISSUER);
        try {
            $material = new PfxMaterial(new SecretValue(file_get_contents($certificate['path'])), new SecretValue($certificate['password']));
            $preparer = new NfseDpsPreparer;
            foreach ([$restricted, $production, $restricted] as $layout) {
                $config = new NfseDpsConfiguration($layout, self::ISSUER, self::MUNICIPALITY);
                $fields = $this->fields($layout->environment);
                $preview = $preparer->preview($config, $fields);
                self::assertStringContainsString('<xDescServ>Serviço &amp; revisão</xDescServ>', $preview);
                self::assertStringContainsString('<vServ>123.40</vServ>', $preview);
                self::assertStringNotContainsString('<Signature', $preview);
                $result = $preparer->prepare($config, $material, new DateTimeImmutable, $fields);
                self::assertSame('DPS355030821122233300018100003000000000000004', $result->id);
                self::assertSame(hash('sha256', $result->xml()), $result->xmlHash);
                $stored = NfsePreparedDps::restore($config, $result->xml(), $result->xmlHash, $result->signerFingerprint, $layout->profileHash);
                self::assertSame($result->xml(), $stored->xml());
                self::assertStringNotContainsString(self::ISSUER, json_encode($result, JSON_THROW_ON_ERROR));

                $tampered = str_replace('123.40', '124.40', $result->xml());
                try {
                    NfsePreparedDps::restore($config, $tampered, hash('sha256', $tampered), $result->signerFingerprint, $layout->profileHash);
                    self::fail('Accepted an invalid digest after recomputing the file hash.');
                } catch (RuntimeException $error) {
                    self::assertSame('DPS signature reference or digest is invalid.', $error->getMessage());
                }
                $other = $layout->environment === 1 ? $restricted : $production;
                try {
                    NfsePreparedDps::restore($config, $result->xml(), $result->xmlHash, $result->signerFingerprint, $other->profileHash);
                    self::fail('Accepted a saved DPS from another layout of the same XML version.');
                } catch (RuntimeException $error) {
                    self::assertSame('Stored DPS was prepared with another technical profile.', $error->getMessage());
                }
            }
        } finally {
            \TestCertificateFile::cleanup($certificate['path']);
        }
    }

    public function test_same_version_does_not_fall_back_to_a_different_schema_or_tenant(): void
    {
        $layout = NfseDpsLayout::open('nt009-restrita-20261124');
        $preparer = new NfseDpsPreparer;
        $config = new NfseDpsConfiguration($layout, self::ISSUER, self::MUNICIPALITY);
        $missingFields = $this->fields(2);
        unset($missingFields['finNFSe'], $missingFields['indDest']);
        $differentTaxpayer = $this->fields(2);
        $differentTaxpayer['prest']['CNPJ'] = '12345678000100';
        foreach ([$missingFields, $differentTaxpayer, $this->fields(1)] as $invalid) {
            try {
                $preparer->preview($config, $invalid);
                self::fail('Accepted an invalid layout, issuer or environment.');
            } catch (RuntimeException $error) {
                self::assertStringNotContainsString(self::ISSUER, $error->getMessage());
            }
        }
        $alpha = $this->fields(2);
        $alpha['prest']['CNPJ'] = 'AB123456000181';
        $alphaConfig = new NfseDpsConfiguration($layout, 'AB123456000181', self::MUNICIPALITY);
        self::assertStringContainsString('DPS35503082AB12345600018100003000000000000004', $preparer->preview($alphaConfig, $alpha));
        $alpha['valores']['vServPrest']['vServ'] = 123.40;
        $this->expectExceptionMessage('DPS leaf values must be bounded UTF-8 strings.');
        $preparer->preview($alphaConfig, $alpha);
    }

    public function test_missing_release_is_reported_explicitly(): void
    {
        $this->expectExceptionMessage('Requested SEFIN schema revision is not installed.');
        NfseDpsLayout::open('nt999-exemplo-inexistente');
    }

    public function test_latest_operation_indicator_catalogue_is_scoped_to_the_restricted_profile_and_date(): void
    {
        $layout = NfseDpsLayout::open('nt009-restrita-20261124');
        self::assertNull($layout->operationIndicatorVersion('2026-10-31'));
        self::assertSame('1.03.00', $layout->operationIndicatorVersion('2026-11-01'));
        self::assertTrue($layout->acceptsOperationIndicator('2026-12-08', '020102'));
        self::assertTrue($layout->acceptsOperationIndicator('2026-10-31', '010104'));
        self::assertFalse($layout->acceptsOperationIndicator('2026-12-08', '010104'));
        self::assertNull(NfseDpsLayout::open('nt004-20260209')->operationIndicatorVersion('2026-12-08'));

        $fields = $this->fields(2);
        $fields['IBSCBS'] = ['cIndOp' => '010104'];
        $this->expectExceptionMessage('DPS cIndOp is unavailable in the selected NFS-e catalogue for this competence.');
        (new NfseDpsPreparer)->preview(new NfseDpsConfiguration($layout, self::ISSUER, self::MUNICIPALITY), $fields);
    }

    private function fields(int $environment): array
    {
        return [
            'tpAmb' => (string) $environment, 'dhEmi' => '2026-12-08T10:15:00-03:00', 'verAplic' => 'vora-test',
            'serie' => '00003', 'nDPS' => '4', 'dCompet' => '2026-12-08', 'tpEmit' => '1',
            ...($environment === 2 ? ['finNFSe' => '0'] : []),
            'cLocEmi' => self::MUNICIPALITY,
            'prest' => ['CNPJ' => self::ISSUER, 'regTrib' => ['opSimpNac' => '1', 'regEspTrib' => '0']],
            ...($environment === 2 ? ['indDest' => '0'] : []),
            'serv' => ['locPrest' => ['cLocPrestacao' => self::MUNICIPALITY], 'cServ' => ['cTribNac' => '010101', 'xDescServ' => 'Serviço & revisão']],
            'valores' => ['vServPrest' => ['vServ' => '123.40'], 'trib' => ['tribMun' => ['tribISSQN' => '1', 'tpRetISSQN' => '1'], 'totTrib' => ['indTotTrib' => '0']]],
        ];
    }
}
