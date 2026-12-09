<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use DOMDocument;
use NFePHP\Common\Signer;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFeDocumentXml;
use sabbajohn\FiscalCore\Runtime\NFeEmissionPreparer;
use sabbajohn\FiscalCore\Runtime\NFePreparedEmission;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use Tests\Support\NFeEmissionFixture as F;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeEmissionFixture.php';

final class NFeEmissionPreparationTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    public function test_offline_preparation_signs_validates_and_freezes_exact_identity_and_bytes_without_defaults(): void
    {
        $material = $this->material();
        $configuration = F::configuration();
        $environment = getenv();
        $globals = [$_ENV, $_SERVER];
        $preparer = new NFeEmissionPreparer;
        $a = $preparer->prepare($configuration, $material, new DateTimeImmutable, F::xml(), F::key(), '000000000000042', true);
        $b = $preparer->prepare($configuration, $material, new DateTimeImmutable, F::xml(), F::key(), '000000000000042', true);
        self::assertSame($a->signedXml(), $b->signedXml());
        self::assertSame($a->xmlHash, hash('sha256', $a->signedXml()));
        self::assertSame(F::key(), $a->expected->accessKey);
        self::assertSame(2, $a->expected->environment);
        self::assertSame('000000000000042', $a->batchId);
        self::assertTrue($a->synchronous);
        self::assertSame('PL_010_V1.30', $a->schema);
        self::assertTrue(Signer::isSigned($a->signedXml(), 'infNFe', [false, false, null, null]));
        self::assertStringNotContainsString("\n", $a->signedXml());
        $certificate = $material->parse(new DateTimeImmutable);
        self::assertSame(openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256'), $a->signerFingerprint);
        $dom = new DOMDocument;
        $dom->loadXML($a->signedXml());
        $digest = $dom->getElementsByTagName('DigestValue')->item(0)->textContent;
        self::assertSame($digest, $a->expected->digestValue);
        $restored = NFePreparedEmission::restore($configuration, $a->signedXml(), F::key(), $a->batchId, true);
        self::assertSame($a->requestHash, $restored->requestHash);
        self::assertSame($a->signedXml(), $restored->signedXml());
        $async = NFePreparedEmission::restore($configuration, $a->signedXml(), F::key(), '000000000000043', false);
        self::assertSame($a->xmlHash, $async->xmlHash);
        self::assertNotSame($a->requestHash, $async->requestHash);
        self::assertFalse($async->synchronous);
        self::assertSame($environment, getenv());
        self::assertSame($globals, [$_ENV, $_SERVER]);
        $json = json_encode($a, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(F::key(), $json);
        self::assertStringNotContainsString('<NFe', $json);
        self::assertStringNotContainsString($digest, $json);
        self::assertStringNotContainsString($a->signedXml(), print_r($a, true));
        $this->expectException(RuntimeException::class);
        serialize($a);
    }

    public function test_identity_and_namespace_mismatches_fail_before_opening_invalid_pfx(): void
    {
        $xml = F::xml();
        $badMaterial = new PfxMaterial(new SecretValue('invalid'), new SecretValue('do-not-leak'));
        $cases = [
            str_replace('<nNF>42</nNF>', '<nNF>43</nNF>', $xml),
            str_replace('<serie>1</serie>', '<serie>2</serie>', $xml),
            str_replace('<cNF>87654321</cNF>', '<cNF>87654322</cNF>', $xml),
            str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $xml),
            str_replace('<dhEmi>2026-11-', '<dhEmi>2026-12-', $xml),
            str_replace('<tpEmis>1</tpEmis>', '<tpEmis>7</tpEmis>', $xml),
            str_replace('<CNPJ>11222333000181</CNPJ>', '<CNPJ>11444777000161</CNPJ>', $xml),
            str_replace('<xNome>EMPRESA SINTETICA</xNome>', '<xNome>OUTRA EMPRESA</xNome>', $xml),
            str_replace('xmlns="http://www.portalfiscal.inf.br/nfe"', 'xmlns="http://www.portalfiscal.inf.br/nfe" xmlns:extra="urn:extra"', $xml),
            str_replace('<NFe ', '<nfe:NFe xmlns:nfe="http://www.portalfiscal.inf.br/nfe" ', str_replace('</NFe>', '</nfe:NFe>', $xml)),
        ];
        foreach ($cases as $input) {
            try {
                (new NFeEmissionPreparer)->prepare(F::configuration(), $badMaterial, new DateTimeImmutable, $input, F::key(), '42', true);
                self::fail('Identity mismatch accepted');
            } catch (RuntimeException $e) {
                self::assertNotSame('Unable to parse PFX material.', $e->getMessage());
                self::assertStringNotContainsString('do-not-leak', $e->getMessage());
            }
        }
    }

    public function test_missing_required_fields_and_non_decimal_values_fail_schema_before_any_transmission(): void
    {
        $material = $this->material();
        foreach ([str_replace('<vNF>10.00</vNF>', '', F::xml()), str_replace('<vNF>10.00</vNF>', '<vNF>1e1</vNF>', F::xml())] as $xml) {
            try {
                (new NFeEmissionPreparer)->prepare(F::configuration(), $material, new DateTimeImmutable, $xml, F::key(), '42', true);
                self::fail('Invalid schema accepted');
            } catch (RuntimeException $e) {
                self::assertSame('NFe XML schema validation failed.', $e->getMessage());
            }
        }
    }

    public function test_signed_bytes_digest_signature_reference_and_algorithms_cannot_be_changed_on_restore(): void
    {
        $prepared = $this->prepared();
        $xml = $prepared->signedXml();
        $dom = new DOMDocument;
        $dom->loadXML($xml);
        $sig = $dom->getElementsByTagName('SignatureValue')->item(0)->textContent;
        $cases = [
            str_replace('<vNF>10.00</vNF>', '<vNF>11.00</vNF>', $xml),
            str_replace($sig, base64_encode(str_repeat('x', 256)), $xml),
            str_replace('URI="#NFe'.F::key().'"', 'URI="#Other"', $xml),
            str_replace('http://www.w3.org/2000/09/xmldsig#rsa-sha1', 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256', $xml),
            '<?xml version="1.0" encoding="UTF-8"?>'.$xml,
        ];
        foreach ($cases as $input) {
            try {
                NFePreparedEmission::restore(F::configuration(), $input, F::key(), '42', true);
                self::fail('Modified signed XML accepted');
            } catch (RuntimeException $e) {
                self::assertStringNotContainsString($sig, $e->getMessage());
                self::assertStringNotContainsString('<NFe', $e->getMessage());
            }
        }
        $this->expectException(RuntimeException::class);
        (new NFeEmissionPreparer)->prepare(F::configuration(), $this->material(), new DateTimeImmutable, $xml, F::key(), '42', true);
    }

    public function test_xml_limits_entities_comments_instructions_and_signature_wrapping_are_refused(): void
    {
        $material = new PfxMaterial(new SecretValue('invalid'), new SecretValue('secret'));
        $xml = F::xml();
        $cases = [
            '<!DOCTYPE NFe SYSTEM "http://127.0.0.1:1/no-network">'.$xml,
            '<!DOCTYPE NFe [<!ENTITY secret SYSTEM "file:///do-not-read">]>'.$xml,
            '<?unsafe do-not-execute?>'.$xml,
            '<!--not-allowed-->'.$xml,
            str_repeat(' ', NFeDocumentXml::MAX_BYTES + 1),
            str_repeat('<x>', 33).$xml.str_repeat('</x>', 33),
            str_replace('</NFe>', '<infNFe Id="NFe'.F::key().'" versao="4.00"/></NFe>', $xml),
            str_replace('</NFe>', '<Signature xmlns="http://www.w3.org/2000/09/xmldsig#"/></NFe>', $xml),
        ];
        foreach ($cases as $input) {
            try {
                (new NFeEmissionPreparer)->prepare(F::configuration(), $material, new DateTimeImmutable, $input, F::key(), '42', true);
                self::fail('Unbounded or ambiguous XML accepted');
            } catch (RuntimeException $e) {
                self::assertNotSame('Unable to parse PFX material.', $e->getMessage());
            }
        }
    }

    public function test_batch_schema_and_configuration_are_explicit_and_no_fallback_is_chosen(): void
    {
        $a = $this->prepared();
        foreach (['', '1e1', str_repeat('1', 16)] as $batch) {
            try {
                NFePreparedEmission::restore(F::configuration(), $a->signedXml(), F::key(), $batch, true);
                self::fail('Invalid batch accepted');
            } catch (RuntimeException $e) {
                self::assertSame('Invalid explicit NFe batch.', $e->getMessage());
            }
        }
        $configuration = new NFeConfiguration('11222333000181', 'EMPRESA SINTETICA', 'SP', 2, 55, 'PL_999_V999', '4.00');
        $this->expectExceptionMessage('Requested NFe schema is not installed.');
        NFePreparedEmission::restore($configuration, $a->signedXml(), F::key(), '42', true);
    }

    private function prepared(): NFePreparedEmission
    {
        return (new NFeEmissionPreparer)->prepare(F::configuration(), $this->material(), new DateTimeImmutable, F::xml(), F::key(), '42', true);
    }

    private function material(): PfxMaterial
    {
        $file = \TestCertificateFile::create('Emission preparation test', 'do-not-leak', '11222333000181');
        $this->files[] = $file['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    }
}
