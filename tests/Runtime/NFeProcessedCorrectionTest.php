<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionInterpreter;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionPreparer;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionQueryInterpreter;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionQueryRequest;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionState;
use sabbajohn\FiscalCore\Runtime\NFeEventXml;
use sabbajohn\FiscalCore\Runtime\NFeExpectedDocument;
use sabbajohn\FiscalCore\Runtime\NFeProcessedCorrection;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use Tests\Support\NFeCorrectionFixture as F;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeCorrectionFixture.php';

final class NFeProcessedCorrectionTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    private function prepared(int $sequence = 1): NFeCorrectionQueryRequest
    {
        $file = \TestCertificateFile::create('Correction artifact', 'synthetic-password', '11222333000181');
        $this->files[] = $file['path'];
        $material = new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
        $cfg = new NFeConfiguration('11222333000181', 'Synthetic', 'SP', 2, 55, 'PL_010_V1.30', '4.00');
        $p = (new NFeCorrectionPreparer)->prepare($cfg, $material, new DateTimeImmutable, F::request(sequence: $sequence));

        return new NFeCorrectionQueryRequest($p, new NFeExpectedDocument($p->expected->accessKey, 2, base64_encode(str_repeat('a', 20))), '135260000000001');
    }

    private function queryResponse(NFeCorrectionQueryRequest $q, string $status = '135'): string
    {
        $r = $q->prepared->expected;
        $dom = new \DOMDocument;
        $dom->loadXML(F::response($r, $status));
        $ret = $dom->saveXML($dom->getElementsByTagName('retEvento')->item(0));
        $auth = '<protNFe versao="4.00"><infProt><tpAmb>2</tpAmb><verAplic>SP_TEST</verAplic><chNFe>'.$r->accessKey.'</chNFe><dhRecbto>'.$r->occurredAt.'</dhRecbto><nProt>'.$q->authorizationProtocol.'</nProt><digVal>'.$q->document->digestValue.'</digVal><cStat>100</cStat><xMotivo>Fixture sintetica</xMotivo></infProt></protNFe>';

        return '<retConsSitNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>2</tpAmb><verAplic>SP_TEST</verAplic><cStat>100</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF><dhRecbto>'.$r->occurredAt.'</dhRecbto><chNFe>'.$r->accessKey.'</chNFe>'.$auth.'<procEventoNFe versao="1.00">'.$q->prepared->signedXml().$ret.'</procEventoNFe></retConsSitNFe>';
    }

    private function deny(\Closure $call): void
    {
        try {
            $call();
            self::fail('Unverified processed correction accepted');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }
    }

    public function test_processed_event_preserves_exact_signed_bytes_signature_hash_and_protocol_without_pfx_or_transport(): void
    {
        foreach ([1, 20] as $sequence) {
            $q = $this->prepared($sequence);
            $response = F::response($q->prepared->expected);
            $p = NFeProcessedCorrection::fromEventResponse($q->prepared, $response);
            self::assertStringContainsString($q->prepared->signedXml(), $p->xml());
            self::assertStringStartsWith('<procEventoNFe ', $p->xml());
            self::assertStringNotContainsString('<envEvento ', $p->xml());
            self::assertStringNotContainsString('<protNFe ', $p->xml());
            self::assertSame(hash('sha256', $p->xml()), $p->sha256);
            self::assertSame('135260000000002', $p->protocol);
            self::assertSame(NFeProcessedCorrection::fromEventResponse($q->prepared, $response)->xml(), $p->xml());
            foreach ([json_encode($p), print_r($p, true)] as $debug) {
                self::assertStringNotContainsString($q->prepared->expected->accessKey, $debug);
                self::assertStringNotContainsString($q->prepared->expected->correction, $debug);
                self::assertStringNotContainsString('SignatureValue', $debug);
            }
            $this->deny(fn () => serialize($p));
        }
    }

    public function test_query_and_direct_event_export_same_processed_xml_including_soap_and_reject_different_signed_event(): void
    {
        $q = $this->prepared();
        $response = $this->queryResponse($q);
        $direct = NFeProcessedCorrection::fromEventResponse($q->prepared, F::response($q->prepared->expected));
        foreach ([$response, '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body><nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeConsultaProtocolo4">'.$response.'</nfeResultMsg></s:Body></s:Envelope>'] as $raw) {
            self::assertSame($direct->xml(), NFeProcessedCorrection::fromQueryResponse($q, $raw)->xml());
        }
        $different = $this->prepared();
        $this->deny(fn () => NFeProcessedCorrection::fromQueryResponse($q, str_replace($q->prepared->signedXml(), $different->prepared->signedXml(), $response)));
        $this->deny(fn () => NFeProcessedCorrection::fromQueryResponse($q, str_replace($q->document->digestValue, base64_encode(str_repeat('b', 20)), $response)));
    }

    public function test_rejection_unlinked_duplicate_mismatched_identity_and_invalid_xml_never_export_processed_confirmation(): void
    {
        $q = $this->prepared();
        foreach (['136', '155', '573', '580'] as $status) {
            $this->deny(fn () => NFeProcessedCorrection::fromEventResponse($q->prepared, F::response($q->prepared->expected, $status)));
            $this->deny(fn () => NFeProcessedCorrection::fromQueryResponse($q, $this->queryResponse($q, $status)));
        }
        $good = F::response($q->prepared->expected);
        foreach (['', str_repeat('x', 1048577), '<!DOCTYPE retEnvEvento [<!ENTITY e SYSTEM "file:///etc/passwd">]>'.$good,
            str_replace('110110', '110111', $good), str_replace('<nSeqEvento>1</nSeqEvento>', '<nSeqEvento>2</nSeqEvento>', $good),
            str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $good), str_replace('<cStat>135</cStat>', '<cStat>100</cStat>', $good)] as $bad) {
            $this->deny(fn () => NFeProcessedCorrection::fromEventResponse($q->prepared, $bad));
        }
        $response = $this->queryResponse($q);
        $dom = new \DOMDocument;
        $dom->loadXML($response);
        $event = $dom->getElementsByTagName('procEventoNFe')->item(0);
        $event->parentNode->appendChild($event->cloneNode(true));
        $this->deny(fn () => NFeProcessedCorrection::fromQueryResponse($q, $dom->saveXML()));
    }

    public function test_query_selects_exact_sequence_among_other_events_and_direct_soap_has_same_export(): void
    {
        $q = $this->prepared(20);
        $other = $this->prepared(1);
        $response = $this->queryResponse($q);
        $extra = new \DOMDocument;
        $extra->loadXML($this->queryResponse($other));
        $proc = $extra->saveXML($extra->getElementsByTagName('procEventoNFe')->item(0));
        $response = str_replace('</retConsSitNFe>', $proc.'</retConsSitNFe>', $response);
        $p = NFeProcessedCorrection::fromQueryResponse($q, $response);
        self::assertStringContainsString('<nSeqEvento>20</nSeqEvento>', $p->xml());
        self::assertStringNotContainsString('<nSeqEvento>1</nSeqEvento>', $p->xml());
        $direct = F::response($q->prepared->expected);
        $soap = '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeRecepcaoEvento4">'.$direct.'</nfeResultMsg></s:Body></s:Envelope>';
        self::assertSame($p->xml(), NFeProcessedCorrection::fromEventResponse($q->prepared, $soap)->xml());
    }

    private function prefix(string $xml): string
    {
        $prefixed = preg_replace('/(<\/?)([A-Za-z][A-Za-z0-9]*)(?=[\s>\/])/', '$1n:$2', $xml);

        return str_replace('xmlns="http://www.portalfiscal.inf.br/nfe"', 'xmlns:n="http://www.portalfiscal.inf.br/nfe"', $prefixed);
    }

    public function test_registered_prefixed_event_response_exports_without_changing_signed_request(): void
    {
        $q = $this->prepared();
        $xml = $this->prefix(F::response($q->prepared->expected));
        self::assertSame(NFeCorrectionState::Registered,
            (new NFeCorrectionInterpreter($q->prepared->schema))->interpret($xml, $q->prepared->expected)->state);
        $p = NFeProcessedCorrection::fromEventResponse($q->prepared, $xml);
        self::assertStringContainsString($q->prepared->signedXml(), $p->xml());
        self::assertStringContainsString('<n:retEvento', $p->xml());
        self::assertSame('135260000000002', $p->protocol);
    }

    public function test_registered_query_with_prefixed_return_exports_without_prefixing_or_resigning_retained_event(): void
    {
        $q = $this->prepared();
        $xml = $this->queryResponse($q);
        $dom = new \DOMDocument;
        $dom->loadXML($xml);
        $ret = $dom->getElementsByTagName('retEvento')->item(0);
        $fragment = $dom->createDocumentFragment();
        $fragment->appendXML($this->prefix($ret->C14N(true, false)));
        $ret->parentNode->replaceChild($fragment, $ret);
        $xml = $dom->saveXML();
        self::assertSame(NFeCorrectionState::Registered,
            (new NFeCorrectionQueryInterpreter($q->prepared->schema))->interpret($xml, $q)->state);
        $p = NFeProcessedCorrection::fromQueryResponse($q, $xml);
        self::assertStringContainsString($q->prepared->signedXml(), $p->xml());
        self::assertStringContainsString('<n:retEvento', $p->xml());
        self::assertSame('135260000000002', $p->protocol);
    }

    public function test_processed_prefix_reader_cannot_be_used_for_requests_or_external_entities(): void
    {
        $q = $this->prepared();
        $request = str_replace('<evento xmlns=', '<evento xmlns:n="http://www.portalfiscal.inf.br/nfe" xmlns=', $q->prepared->signedXml());
        $this->deny(fn () => NFeEventXml::load($request, 'evento', 65536));
        foreach ([$request, '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"/>',
            '<!DOCTYPE procEventoNFe [<!ENTITY e SYSTEM "file:///etc/passwd">]><procEventoNFe xmlns="http://www.portalfiscal.inf.br/nfe"/>',
            str_repeat('x', 1048577)] as $bad) {
            $this->deny(fn () => NFeEventXml::loadProcessedEvent($bad, 1048576));
        }
    }
}
