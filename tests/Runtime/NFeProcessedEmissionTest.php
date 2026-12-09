<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeDocumentXml;
use sabbajohn\FiscalCore\Runtime\NFeEmissionPreparer;
use sabbajohn\FiscalCore\Runtime\NFeExpectedDocument;
use sabbajohn\FiscalCore\Runtime\NFePreparedEmission;
use sabbajohn\FiscalCore\Runtime\NFeProcessedEmission;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use Tests\Support\NFeEmissionFixture as F;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeEmissionFixture.php';

final class NFeProcessedEmissionTest extends TestCase
{
    private const RECEIPT = '351000000000001';

    private function prepared(): NFePreparedEmission
    {
        $file = \TestCertificateFile::create('Processed NFe test', 'synthetic-only', '11222333000181');
        try {
            return (new NFeEmissionPreparer)->prepare(F::configuration(), new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password'])),
                new DateTimeImmutable, F::xml(), F::key(), '42', true);
        } finally {
            \TestCertificateFile::cleanup($file['path']);
        }
    }

    private function protocol(NFeExpectedDocument $e, string $status = '100', string $number = '135260000000001'): string
    {
        return '<protNFe versao="4.00"><infProt><tpAmb>'.$e->environment.'</tpAmb><verAplic>SP_TEST</verAplic><chNFe>'.$e->accessKey.'</chNFe>'
            .'<dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto><nProt>'.$number.'</nProt><digVal>'.$e->digestValue.'</digVal><cStat>'.$status.'</cStat><xMotivo>Fixture sintetica</xMotivo></infProt></protNFe>';
    }

    private function response(NFeExpectedDocument $e, string $operation = 'submission', string $status = '100', ?string $protocol = null): string
    {
        $root = match ($operation) {
            'submission' => 'retEnviNFe', 'receipt' => 'retConsReciNFe', 'key' => 'retConsSitNFe',
        };
        $detail = $protocol ?? $this->protocol($e, $status);
        $code = $operation === 'key' ? $status : '104';
        $date = '<dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto>';

        return '<'.$root.' xmlns="'.NFeDocumentXml::NS.'" versao="4.00"><tpAmb>'.$e->environment.'</tpAmb><verAplic>SP_TEST</verAplic>'
            .($operation === 'receipt' ? '<nRec>'.self::RECEIPT.'</nRec>' : '').'<cStat>'.$code.'</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF>'
            .($operation === 'key' ? $date.'<chNFe>'.$e->accessKey.'</chNFe>' : $date).$detail.'</'.$root.'>';
    }

    private function build(NFePreparedEmission $p, string $response, string $operation): NFeProcessedEmission
    {
        return match ($operation) {
            'submission' => NFeProcessedEmission::fromSubmissionResponse($p, $response),
            'receipt' => NFeProcessedEmission::fromReceiptResponse($p, $response, self::RECEIPT),
            'key' => NFeProcessedEmission::fromKeyResponse($p, $response),
        };
    }

    private function deny(\Closure $call): void
    {
        try {
            $call();
            self::fail('Unverified processed NFe accepted');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }
    }

    public function test_submission_receipt_and_key_export_identical_validated_xml_with_original_signature_and_protocol(): void
    {
        $p = $this->prepared(); // Synthetic PFX is already deleted before any export.
        $environment = getenv();
        $globals = [$_ENV, $_SERVER];
        foreach (['100', '150'] as $status) {
            foreach (['135260000000001', '13526000000000001'] as $number) {
                $protocol = $this->protocol($p->expected, $status, $number);
                $first = null;
                foreach (['submission', 'receipt', 'key'] as $operation) {
                    $out = $this->build($p, $this->response($p->expected, $operation, $status, $protocol), $operation);
                    self::assertStringStartsWith('<nfeProc ', $out->xml());
                    self::assertStringContainsString($p->signedXml(), $out->xml());
                    self::assertStringNotContainsString('retEnviNFe', $out->xml());
                    self::assertSame(hash('sha256', $out->xml()), $out->sha256);
                    self::assertSame($number, $out->protocol);
                    self::assertSame('2026-11-30T10:00:00-03:00', $out->receivedAt);
                    $dom = NFeDocumentXml::loadProcessed($out->xml());
                    NFeDocumentXml::validate($dom, $p->schema, 'procNFe');
                    $p->assertEmbeddedSignature(NFeDocumentXml::child($dom->documentElement, 'NFe'));
                    if ($first !== null) {
                        self::assertSame($first, $out->xml());
                    }
                    $first = $out->xml();
                }
            }
        }
        self::assertSame($environment, getenv());
        self::assertSame($globals, [$_ENV, $_SERVER]);
    }

    public function test_batch_selects_expected_document_and_rejects_ambiguous_or_different_document(): void
    {
        $p = $this->prepared();
        $other = new NFeExpectedDocument(F::key('11444777000161'), 2, base64_encode(sha1('other', true)));
        foreach (['submission', 'receipt'] as $operation) {
            $expected = $this->build($p, $this->response($p->expected, $operation), $operation);
            $response = $this->response($p->expected, $operation, protocol: $this->protocol($other).$this->protocol($p->expected));
            if ($operation === 'receipt') {
                self::assertSame($expected->xml(), $this->build($p, $response, $operation)->xml());
            } else {
                // Synchronous retEnviNFe schema permits one protocol; receipt batches permit up to50.
                $this->deny(fn () => $this->build($p, $response, $operation));
            }
            self::assertStringNotContainsString($other->accessKey, $expected->xml());
            $this->deny(fn () => $this->build($p, $this->response($p->expected, $operation, protocol: $this->protocol($p->expected).$this->protocol($p->expected)), $operation));
            $this->deny(fn () => $this->build($p, $this->response($p->expected, $operation, protocol: $this->protocol($other)), $operation));
        }
    }

    public function test_authorization_never_follows_accepted_pending_denied_rejected_or_unknown_status(): void
    {
        $p = $this->prepared();
        foreach (['submission', 'receipt', 'key'] as $operation) {
            foreach (['110', '101', '135', '204', '297', '302', '539', '999'] as $status) {
                $this->deny(fn () => $this->build($p, $this->response($p->expected, $operation, $status), $operation));
            }
        }
        $accepted = str_replace('<cStat>104</cStat>', '<cStat>103</cStat>', $this->response($p->expected, protocol: '<infRec><nRec>'.self::RECEIPT.'</nRec><tMed>1</tMed></infRec>'));
        $pending = str_replace('<cStat>104</cStat>', '<cStat>105</cStat>', $this->response($p->expected, 'receipt', protocol: ''));
        $this->deny(fn () => NFeProcessedEmission::fromSubmissionResponse($p, $accepted));
        $this->deny(fn () => NFeProcessedEmission::fromReceiptResponse($p, $pending, self::RECEIPT));
    }

    public function test_key_environment_digest_protocol_receipt_and_operation_must_match_physical_response(): void
    {
        $p = $this->prepared();
        foreach (['submission', 'receipt', 'key'] as $operation) {
            $good = $this->response($p->expected, $operation);
            foreach ([str_replace($p->expected->accessKey, F::key('11444777000161'), $good),
                str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $good),
                str_replace($p->expected->digestValue, base64_encode(sha1('wrong', true)), $good),
                str_replace('<digVal>'.$p->expected->digestValue.'</digVal>', '', $good),
                str_replace('<nProt>135260000000001</nProt>', '', $good),
                str_replace('135260000000001', '000000000000000', $good)] as $bad) {
                $this->deny(fn () => $this->build($p, $bad, $operation));
            }
        }
        $this->deny(fn () => NFeProcessedEmission::fromReceiptResponse($p, $this->response($p->expected, 'receipt'), '351000000000002'));
        $this->deny(fn () => NFeProcessedEmission::fromReceiptResponse($p, $this->response($p->expected, 'receipt'), 'bad'));
        $this->deny(fn () => NFeProcessedEmission::fromKeyResponse($p, $this->response($p->expected)));
        $this->deny(fn () => NFeProcessedEmission::fromSubmissionResponse($p, $this->response($p->expected, 'key')));
    }

    private function prefix(string $xml): string
    {
        return str_replace('xmlns="'.NFeDocumentXml::NS.'"', 'xmlns:n="'.NFeDocumentXml::NS.'"', preg_replace('/(<\/?)([A-Za-z][A-Za-z0-9]*)(?=[\s>\/])/', '$1n:$2', $xml));
    }

    public function test_prefixes_and_both_soap_versions_preserve_signed_request_and_exact_payload_selection(): void
    {
        $p = $this->prepared();
        foreach (['submission' => 'NFeAutorizacao4', 'receipt' => 'NFeRetAutorizacao4', 'key' => 'NFeConsultaProtocolo4'] as $operation => $service) {
            $raw = $this->response($p->expected, $operation);
            $expected = $this->build($p, $raw, $operation);
            foreach ([$raw, $this->prefix($raw)] as $response) {
                foreach (['http://schemas.xmlsoap.org/soap/envelope/', 'http://www.w3.org/2003/05/soap-envelope'] as $soapNs) {
                    $soap = '<s:Envelope xmlns:s="'.$soapNs.'"><s:Body><nfeResultMsg xmlns="'.NFeDocumentXml::NS.'/wsdl/'.$service.'">'.$response.'</nfeResultMsg></s:Body></s:Envelope>';
                    $out = $this->build($p, $soap, $operation);
                    self::assertStringContainsString($p->signedXml(), $out->xml());
                    self::assertSame($expected->protocol, $out->protocol);
                    self::assertSame($out->xml(), $this->build($p, $response, $operation)->xml());
                    $this->deny(fn () => $this->build($p, str_replace('/wsdl/'.$service, '/wsdl/OtherService', $soap), $operation));
                    $this->deny(fn () => $this->build($p, str_replace('</s:Body>', '<nfeResultMsg xmlns="'.NFeDocumentXml::NS.'/wsdl/'.$service.'">'.$response.'</nfeResultMsg></s:Body>', $soap), $operation));
                }
            }
        }
    }

    public function test_embedded_signature_is_reverified_in_final_ancestor_context_and_tampering_is_rejected(): void
    {
        $p = $this->prepared();
        $out = NFeProcessedEmission::fromSubmissionResponse($p, $this->response($p->expected));
        $dom = NFeDocumentXml::loadProcessed($out->xml());
        $p->assertEmbeddedSignature(NFeDocumentXml::child($dom->documentElement, 'NFe'));
        $dom->documentElement->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:extra', 'urn:inherited');
        $this->deny(fn () => $p->assertEmbeddedSignature(NFeDocumentXml::child($dom->documentElement, 'NFe')));
        $dom = NFeDocumentXml::loadProcessed(str_replace('<vNF>10.00</vNF>', '<vNF>11.00</vNF>', $out->xml()));
        $this->deny(fn () => $p->assertEmbeddedSignature(NFeDocumentXml::child($dom->documentElement, 'NFe')));
    }

    public function test_bounded_processed_reader_keeps_request_namespace_dtd_root_and_size_guards(): void
    {
        $p = $this->prepared();
        $response = $this->response($p->expected);
        foreach (['', str_repeat('x', 1048577), '<!DOCTYPE retEnviNFe [<!ENTITY e SYSTEM "file:///etc/passwd">]>'.$response,
            '<?unsafe data?>'.$response, '<nfeProc xmlns="'.NFeDocumentXml::NS.'" versao="4.00"/>'] as $bad) {
            $this->deny(fn () => NFeProcessedEmission::fromSubmissionResponse($p, $bad));
        }
        foreach (['', str_repeat('x', 1048577), '<!DOCTYPE nfeProc><nfeProc xmlns="'.NFeDocumentXml::NS.'"/>', $p->signedXml(),
            '<?unsafe data?><nfeProc xmlns="'.NFeDocumentXml::NS.'"/>'] as $bad) {
            $this->deny(fn () => NFeDocumentXml::loadProcessed($bad));
        }
        $this->deny(fn () => NFeDocumentXml::load($this->prefix($p->signedXml())));
        $this->deny(fn () => NFeDocumentXml::load(str_replace('<NFe ', '<NFe xmlns:extra="urn:extra" ', $p->signedXml())));
    }

    public function test_metadata_and_debug_never_disclose_xml_identity_or_signature_and_serialization_is_refused(): void
    {
        $p = $this->prepared();
        $out = NFeProcessedEmission::fromSubmissionResponse($p, $this->response($p->expected));
        foreach ([json_encode($out, JSON_THROW_ON_ERROR), print_r($out, true)] as $safe) {
            foreach ([$p->expected->accessKey, '11222333000181', 'EMPRESA SINTETICA', 'SignatureValue', '<nfeProc'] as $secret) {
                self::assertStringNotContainsString($secret, $safe);
            }
        }
        $this->deny(fn () => serialize($out));
    }
}
