<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFeInvalidationPreparer;
use sabbajohn\FiscalCore\Runtime\NFeInvalidationRequest;
use sabbajohn\FiscalCore\Runtime\NFeInvalidationXml;
use sabbajohn\FiscalCore\Runtime\NFePreparedInvalidation;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;

require_once __DIR__.'/../Support/TestCertificateFile.php';

final class NFeInvalidationTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    private function request(int $model = 55, string $reason = 'Inutilizacao de faixa por quebra de sequencia.'): NFeInvalidationRequest
    {
        return new NFeInvalidationRequest('11222333000181', 'SP', 2, $model, 2026, 1, 42, 45, $reason);
    }

    private function configuration(int $model = 55): NFeConfiguration
    {
        return new NFeConfiguration('11222333000181', 'EMITENTE SINTETICO', 'SP', 2, $model, 'PL_010_V1.30', '4.00',
            $model === 65 ? new SecretValue('synthetic-csc-only') : null, $model === 65 ? '1' : null, $model === 65 ? '300' : null);
    }

    private function material(): PfxMaterial
    {
        $f = \TestCertificateFile::create('Inutilizacao sintetica', cnpj: '11222333000181');
        $this->files[] = $f['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($f['path'])), new SecretValue($f['password']));
    }

    public function test_explicit_range_rejects_bad_identity_boundaries_and_implicit_year(): void
    {
        $base = ['11222333000181', 'SP', 2, 55, 2026, 1, 42, 45, 'Inutilizacao de faixa por quebra de sequencia.'];
        foreach ([[0, '11222333000'], [0, '1122233300018!'], [0, '11222333000181'."\n"], [1, 'sp'], [1, 'EX'],
            [2, 0], [2, 3], [3, 57], [4, 26], [4, 2005], [4, 2100], [5, -1], [5, 1000],
            [6, 0], [6, 46], [7, 41], [7, 1000000000], [8, str_repeat('a', 14)], [8, str_repeat('a', 256)],
            [8, "Justificativa com\ncontrole"], [8, ' Justificativa com espaco'], [8, 'Justificativa <xml> rejeitada']] as [$field, $value]) {
            $args = $base;
            $args[$field] = $value;
            try {
                new NFeInvalidationRequest(...$args);
                self::fail('Invalid range accepted at field '.$field);
            } catch (RuntimeException $e) {
                self::assertSame('Invalid explicit NFe invalidation request.', $e->getMessage());
            }
        }
        self::assertSame('ID35261122233300018155001000000042000000045', $this->request()->requestId());
        $single = new NFeInvalidationRequest($base[0], 'SP', 2, 55, 2006, 0, 1, 1, $base[8]);
        self::assertSame('ID35061122233300018155000000000001000000001', $single->requestId());
        $last = new NFeInvalidationRequest($base[0], 'SP', 2, 65, 2099, 999, 999999999, 999999999, $base[8]);
        self::assertSame('ID35991122233300018165999999999999999999999', $last->requestId());
    }

    public function test_offline_signing_and_restore_preserve_exact_bytes_for_both_models(): void
    {
        $env = getenv();
        $material = $this->material();
        foreach ([55, 65] as $model) {
            $config = $this->configuration($model);
            $r = $this->request($model, 'Justificativa com decisão & conferência sintética.');
            $p = (new NFeInvalidationPreparer)->prepare($config, $material, new DateTimeImmutable, $r);
            self::assertSame($r, $p->expected);
            self::assertSame(hash('sha256', $p->requestXml()), $p->requestHash);
            self::assertStringContainsString('<xJust>Justificativa com decisão &amp; conferência sintética.</xJust>', $p->requestXml());
            self::assertStringStartsWith('<inutNFe ', $p->requestXml());
            self::assertStringNotContainsString('<?xml', $p->requestXml());
            $restored = NFePreparedInvalidation::restore($config, $p->requestXml(), $r);
            self::assertSame($p->requestXml(), $restored->requestXml());
            self::assertSame($p->requestHash, $restored->requestHash);
            self::assertSame($p->signerFingerprint, $restored->signerFingerprint);
            $restored->assertConfiguration($config);
            self::assertStringNotContainsString($r->issuerDocument, print_r($p, true));
            self::assertStringNotContainsString($r->justification, json_encode($p));
        }
        self::assertSame($env, getenv());
    }

    public function test_restore_refuses_tampering_entities_wrong_identity_and_signature(): void
    {
        $r = $this->request();
        $config = $this->configuration();
        $p = (new NFeInvalidationPreparer)->prepare($config, $this->material(), new DateTimeImmutable, $r);
        $xml = $p->requestXml();
        $bad = [
            ' '.$xml, $xml."\n", '<?xml version="1.0"?>'.$xml,
            '<wrapper>'.$xml.'</wrapper>', '<!DOCTYPE inutNFe [<!ENTITY a SYSTEM "file:///etc/passwd">]>'.$xml,
            str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $xml),
            str_replace('<ano>26</ano>', '<ano>25</ano>', $xml),
            str_replace('<serie>1</serie>', '<serie>2</serie>', $xml),
            str_replace('<nNFIni>42</nNFIni>', '<nNFIni>41</nNFIni>', $xml),
            str_replace('<nNFFin>45</nNFFin>', '<nNFFin>46</nNFFin>', $xml),
            str_replace('INUTILIZAR', 'CONSULTAR', $xml),
            str_replace('11222333000181', '11444777000161', $xml),
            str_replace('http://www.portalfiscal.inf.br/nfe', 'urn:other', $xml),
            str_replace('rsa-sha1', 'rsa-sha256', $xml),
            str_replace('URI="#'.$r->requestId().'"', 'URI="#other"', $xml),
            preg_replace('~<DigestValue>[^<]+</DigestValue>~', '<DigestValue>'.base64_encode(str_repeat('x', 20)).'</DigestValue>', $xml),
            preg_replace('~<SignatureValue>[^<]+</SignatureValue>~', '<SignatureValue>'.base64_encode(str_repeat('x', 256)).'</SignatureValue>', $xml),
            $xml.str_repeat(' ', NFeInvalidationXml::MAX_REQUEST_BYTES),
        ];
        foreach ($bad as $index => $altered) {
            self::assertNotSame($xml, $altered);
            try {
                NFePreparedInvalidation::restore($config, $altered, $r);
                self::fail('Invalid signed request accepted: '.$index);
            } catch (RuntimeException $e) {
                self::assertStringNotContainsString($r->justification, $e->getMessage());
            }
        }
    }

    public function test_mismatched_context_is_rejected_before_pfx_parsing_and_prepared_restore(): void
    {
        $r = $this->request();
        $invalid = new PfxMaterial(new SecretValue('not-pfx'), new SecretValue('not-a-password'));
        foreach ([new NFeConfiguration('11444777000161', 'OUTRO', 'SP', 2, 55, 'PL_010_V1.30', '4.00'),
            new NFeConfiguration($r->issuerDocument, 'OUTRO', 'RJ', 2, 55, 'PL_010_V1.30', '4.00'),
            new NFeConfiguration($r->issuerDocument, 'OUTRO', 'SP', 1, 55, 'PL_010_V1.30', '4.00'), $this->configuration(65)] as $config) {
            try {
                (new NFeInvalidationPreparer)->prepare($config, $invalid, new DateTimeImmutable, $r);
                self::fail('Mismatched context accepted');
            } catch (RuntimeException $e) {
                self::assertSame('Invalidation does not match operation configuration.', $e->getMessage());
            }
        }
    }

    public function test_future_year_is_refused_before_material_and_historical_restore_keeps_original_context(): void
    {
        $request = new NFeInvalidationRequest('11222333000181', 'SP', 2, 55, 2027, 1, 42, 45, 'Justificativa sintetica de inutilizacao.');
        try {
            (new NFeInvalidationPreparer)->prepare($this->configuration(),
                new PfxMaterial(new SecretValue('not-pfx'), new SecretValue('not-a-password')),
                new DateTimeImmutable('2026-12-31T23:59:59-03:00'), $request);
            self::fail('Future year accepted');
        } catch (RuntimeException $e) {
            self::assertSame('Invalidation year exceeds the explicit operation year.', $e->getMessage());
        }
        $p = (new NFeInvalidationPreparer)->prepare($this->configuration(), $this->material(), new DateTimeImmutable, $this->request());
        foreach ([new NFeConfiguration('11222333000181', 'OTHER NAME', 'SP', 2, 55, 'PL_010_V1.30', '4.00'),
            new NFeConfiguration('11222333000181', 'EMITENTE SINTETICO', 'SP', 2, 55, 'PL_009_V4', '4.00')] as $other) {
            try {
                $p->assertConfiguration($other);
                self::fail('Changed prepared context accepted');
            } catch (RuntimeException $e) {
                self::assertSame('Prepared invalidation configuration mismatch.', $e->getMessage());
            }
        }
    }

    public function test_redaction_nonserialization_and_exact_utf8_justification_limits(): void
    {
        $r = $this->request();
        foreach ([json_encode($r), print_r($r, true)] as $view) {
            self::assertStringNotContainsString($r->issuerDocument, $view);
            self::assertStringNotContainsString($r->justification, $view);
        }
        foreach ([$r, (new NFeInvalidationPreparer)->prepare($this->configuration(), $this->material(), new DateTimeImmutable, $r)] as $value) {
            try {
                serialize($value);
                self::fail('Sensitive request serialized');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('cannot be serialized', $e->getMessage());
            }
        }
        $material = $this->material();
        foreach ([str_repeat('a', 15), str_repeat('á', 255)] as $reason) {
            $p = (new NFeInvalidationPreparer)->prepare($this->configuration(), $material, new DateTimeImmutable, $this->request(reason: $reason));
            $dom = NFeInvalidationXml::load($p->requestXml());
            self::assertSame($reason, $dom->getElementsByTagName('xJust')->item(0)->textContent);
        }
    }
}
