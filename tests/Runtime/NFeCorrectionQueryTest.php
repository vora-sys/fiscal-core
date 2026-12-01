<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionPreparer;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionQueryClient;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionQueryInterpreter;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionQueryRequest;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionState;
use sabbajohn\FiscalCore\Runtime\NFeExpectedDocument;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;
use Tests\Support\NFeCorrectionFixture as F;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeCorrectionFixture.php';

final class NFeCorrectionQueryTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    private function configuration(string $issuer = '11222333000181', int $environment = 2): NFeConfiguration
    {
        return new NFeConfiguration($issuer, 'Synthetic', 'SP', $environment, 55, 'PL_010_V1.30', '4.00');
    }

    private function material(string $issuer = '11222333000181'): PfxMaterial
    {
        $file = \TestCertificateFile::create('Correction query', 'do-not-leak', $issuer);
        $this->files[] = $file['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    }

    private function prepared(string $issuer = '11222333000181', int $environment = 2, int $sequence = 1): NFeCorrectionQueryRequest
    {
        $p = (new NFeCorrectionPreparer)->prepare($this->configuration($issuer, $environment), $this->material($issuer), new DateTimeImmutable, F::request($issuer, $environment, sequence: $sequence));

        return new NFeCorrectionQueryRequest($p, new NFeExpectedDocument($p->expected->accessKey, $environment, base64_encode(str_repeat('a', 20))), '135260000000001');
    }

    private function response(NFeCorrectionQueryRequest $p, string $queryStatus = '100', string $eventStatus = '135'): string
    {
        $r = $p->prepared->expected;
        $dom = new \DOMDocument;
        $dom->loadXML(F::response($r, $eventStatus));
        $event = $dom->getElementsByTagName('retEvento')->item(0);

        $auth = in_array($queryStatus, ['100', '150'], true) ? $this->authorization($p) : '';

        return '<retConsSitNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>'.$r->environment.'</tpAmb><verAplic>SP_TEST</verAplic><cStat>'.$queryStatus.'</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF><dhRecbto>'.$r->occurredAt.'</dhRecbto><chNFe>'.$r->accessKey.'</chNFe>'.$auth.'<procEventoNFe versao="1.00">'.$p->prepared->signedXml().$dom->saveXML($event).'</procEventoNFe></retConsSitNFe>';
    }

    private function soap(string $xml, string $namespace = 'http://www.w3.org/2003/05/soap-envelope'): string
    {
        return '<s:Envelope xmlns:s="'.$namespace.'"><s:Body><nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeConsultaProtocolo4">'.$xml.'</nfeResultMsg></s:Body></s:Envelope>';
    }

    private function authorization(NFeCorrectionQueryRequest $p): string
    {
        $r = $p->prepared->expected;

        return '<protNFe versao="4.00"><infProt><tpAmb>'.$r->environment.'</tpAmb><verAplic>SP_TEST</verAplic><chNFe>'.$r->accessKey.'</chNFe><dhRecbto>'.$r->occurredAt.'</dhRecbto><nProt>'.$p->authorizationProtocol.'</nProt><digVal>'.$p->document->digestValue.'</digVal><cStat>100</cStat><xMotivo>Fixture sintetica</xMotivo></infProt></protNFe>';
    }

    public function test_query_confirms_only_135_with_exact_retained_event_and_original_authorization(): void
    {
        foreach ([1, 20] as $sequence) {
            $p = $this->prepared(sequence: $sequence);
            $parser = new NFeCorrectionQueryInterpreter($p->prepared->schema);
            foreach (['100', '150', '101', '151'] as $general) {
                $xml = $this->response($p, $general, '135');
                foreach ([$xml, $this->soap($xml), $this->soap($xml, 'http://schemas.xmlsoap.org/soap/envelope/')] as $raw) {
                    $r = $parser->interpret($raw, $p);
                    self::assertSame(NFeCorrectionState::Registered, $r->state, $r->reason);
                    self::assertSame('135260000000002', $r->protocol);
                    self::assertNotSame($p->authorizationProtocol, $r->protocol);
                    self::assertFalse($r->requiresReconciliation());
                }
            }
        }
    }

    public function test_identity_signature_and_protocol_mutations_are_not_confirmations(): void
    {
        $p = $this->prepared();
        $xml = $this->response($p);
        $parser = new NFeCorrectionQueryInterpreter($p->prepared->schema);
        $cases = [
            str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $xml),
            str_replace('<cUF>35</cUF>', '<cUF>43</cUF>', $xml),
            str_replace('<procEventoNFe versao="1.00">', '<procEventoNFe versao="2.00">', $xml),
            str_replace('<retEvento versao="1.00">', '<retEvento versao="2.00">', $xml),
            str_replace('<cOrgao>35</cOrgao>', '<cOrgao>43</cOrgao>', $xml),
            str_replace($p->prepared->expected->accessKey, F::request('22222222000122')->accessKey, $xml),
            str_replace($p->prepared->expected->correction, 'Cancelamento por outro pedido sintetico.', $xml),
            str_replace('<nSeqEvento>1</nSeqEvento>', '<nSeqEvento>2</nSeqEvento>', $xml),
            str_replace('110110', '110111', $xml),
            str_replace('<nProt>135260000000001</nProt>', '<nProt>135260000000004</nProt>', $xml),
            str_replace('<nProt>135260000000002</nProt>', '', $xml),
            str_replace('<nProt>135260000000002</nProt>', '<nProt>000000000000000</nProt>', $xml),
            str_replace('</dhRegEvento>', 'invalid</dhRegEvento>', $xml),
            str_replace('<infEvento><tpAmb>', '<infEvento Id="ID135260000000009"><tpAmb>', $xml),
            preg_replace('/<SignatureValue>[^<]+/', '<SignatureValue>'.base64_encode('wrong signature'), $xml),
            str_replace('</retConsSitNFe>', substr($xml, strpos($xml, '<procEventoNFe'), strpos($xml, '</procEventoNFe>') + strlen('</procEventoNFe>') - strpos($xml, '<procEventoNFe')).'</retConsSitNFe>', $xml),
        ];
        foreach ($cases as $raw) {
            $r = $parser->interpret($raw, $p);
            self::assertSame(NFeCorrectionState::Unknown, $r->state, $r->reason);
            self::assertTrue($r->requiresReconciliation());
            self::assertNull($r->protocol);
        }
    }

    public function test_general_status_and_event_not_linked_duplicate_or_request_rejection_never_confirm(): void
    {
        $p = $this->prepared();
        $parser = new NFeCorrectionQueryInterpreter($p->prepared->schema);
        foreach (['110', '217', '573', '999'] as $status) {
            self::assertSame(NFeCorrectionState::Unknown, $parser->interpret($this->response($p, $status), $p)->state);
        }
        foreach (['155', '136', '573', '594', '222'] as $event) {
            $r = $parser->interpret($this->response($p, '101', $event), $p);
            self::assertSame(NFeCorrectionState::Unknown, $r->state);
            self::assertNull($r->protocol);
        }
        $xml = preg_replace('/<procEventoNFe .*<\/procEventoNFe>/', '', $this->response($p));
        self::assertSame('correction_query_event_missing', $parser->interpret($xml, $p)->reason);
    }

    public function test_xml_boundary_rejects_wrong_service_wrapping_xxe_and_size_depth_and_schema(): void
    {
        $p = $this->prepared();
        $xml = $this->response($p);
        $parser = new NFeCorrectionQueryInterpreter($p->prepared->schema);
        foreach ([
            '<!DOCTYPE x [<!ENTITY ext SYSTEM "file:///etc/passwd">]>'.$xml,
            str_repeat(' ', $parser::MAX_BYTES).$xml,
            str_replace('<xMotivo>', '<!-- comment --><xMotivo>', $xml),
            str_replace('NFeConsultaProtocolo4', 'NFeRecepcaoEvento4', $this->soap($xml)),
            str_replace('</s:Body>', '<extra/></s:Body>', $this->soap($xml)),
            str_replace('</nfeResultMsg>', $xml.'</nfeResultMsg>', $this->soap($xml)),
            str_replace('versao="4.00"', 'versao="3.10"', $xml),
            '<html>HTTP200</html>',
            str_replace('<xMotivo>Fixture sintetica</xMotivo>', '<xMotivo>'.str_repeat('<a>', 40).'deep'.str_repeat('</a>', 40).'</xMotivo>', $xml),
        ] as $raw) {
            self::assertSame('correction_query_response_invalid', $parser->interpret($raw, $p)->reason);
        }
        foreach (['../PL_010_V1.30', 'PL_999_V9'] as $schema) {
            try {
                new NFeCorrectionQueryInterpreter($schema);
                self::fail('Invalid schema accepted');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_other_correction_sequences_and_cancellation_do_not_confirm_target_and_count_is_bounded(): void
    {
        $p = $this->prepared();
        $xml = $this->response($p);
        $parser = new NFeCorrectionQueryInterpreter($p->prepared->schema);
        preg_match('/<procEventoNFe .*<\/procEventoNFe>/', $xml, $matches);
        $other = str_replace(['110110', '<xEvento>Carta de Correcao registrada</xEvento>'], ['110111', '<xEvento>Cancelamento</xEvento>'], $matches[0]);
        self::assertSame(NFeCorrectionState::Registered, $parser->interpret(str_replace('</retConsSitNFe>', $other.'</retConsSitNFe>', $xml), $p)->state);
        self::assertSame('correction_query_event_missing', $parser->interpret(str_replace($matches[0], $other, $xml), $p)->reason);
        $otherSequence = str_replace('<nSeqEvento>1</nSeqEvento>', '<nSeqEvento>2</nSeqEvento>', $matches[0]);
        self::assertSame('correction_query_event_missing', $parser->interpret(str_replace($matches[0], $otherSequence, $xml), $p)->reason);
        $events = '';
        for ($n = 1; $n <= 64; $n++) {
            $events .= str_replace(['<nSeqEvento>1</nSeqEvento>', 'ID110111'.$p->prepared->expected->accessKey.'01'], ['<nSeqEvento>'.$n.'</nSeqEvento>', 'ID110111'.$p->prepared->expected->accessKey.str_pad((string) $n, 2, '0', STR_PAD_LEFT)], $other);
        }
        self::assertSame('correction_query_events_excessive', $parser->interpret(str_replace('</retConsSitNFe>', $events.'</retConsSitNFe>', $xml), $p)->reason);
    }

    public function test_authorization_missing_or_different_digest_and_protocol_never_confirm(): void
    {
        $p = $this->prepared();
        $xml = $this->response($p);
        $parser = new NFeCorrectionQueryInterpreter($p->prepared->schema);
        foreach ([
            str_replace($this->authorization($p), '', $xml),
            str_replace($p->authorizationProtocol, '135260000000099', $xml),
            str_replace($p->document->digestValue, base64_encode(str_repeat('b', 20)), $xml),
        ] as $raw) {
            self::assertSame(NFeCorrectionState::Unknown, $parser->interpret($raw, $p)->state);
        }
        $withoutEvent = preg_replace('/<procEventoNFe .*<\/procEventoNFe>/', '', $xml);
        self::assertSame('correction_query_event_missing', $parser->interpret($withoutEvent, $p)->reason);
    }

    public function test_expected_original_document_and_protocol_are_explicit_and_cannot_be_serialized(): void
    {
        $p = $this->prepared();
        foreach (['CCE20261201000000', '000000000000000', '1'] as $protocol) {
            try {
                new NFeCorrectionQueryRequest($p->prepared, $p->document, $protocol);
                self::fail('Invalid authorization accepted');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
        try {
            new NFeCorrectionQueryRequest($p->prepared, new NFeExpectedDocument(F::request('22222222000122')->accessKey, 2, $p->document->digestValue), $p->authorizationProtocol);
            self::fail('Unrelated invoice identity accepted');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }
        self::assertStringNotContainsString($p->authorizationProtocol, print_r($p, true));
        self::assertStringNotContainsString($p->document->accessKey, json_encode($p, JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        serialize($p);
    }

    public function test_configuration_mismatch_stops_before_current_certificate_and_transport(): void
    {
        $p = $this->prepared();
        $factory = new CorrectionQueryTestTransport;
        $client = new NFeCorrectionQueryClient(new NFeRuntime($factory));
        $invalid = new PfxMaterial(new SecretValue('invalid'), new SecretValue('secret'));
        foreach ([$this->configuration('22222222000122'), $this->configuration(environment: 1), new NFeConfiguration('11222333000181', 'Synthetic', 'AM', 2, 55, 'PL_010_V1.30', '4.00')] as $cfg) {
            try {
                $client->query($cfg, $invalid, new DateTimeImmutable, $p, fn () => self::fail('Invalid identity reached guard'));
                self::fail('Invalid identity queried');
            } catch (RuntimeException $error) {
                self::assertSame('Correction does not match operation configuration.', $error->getMessage());
            }
        }
        self::assertSame([], $factory->directories);
    }

    public function test_oversized_response_retains_only_hash_and_length_and_forbids_serialization(): void
    {
        $p = $this->prepared();
        $raw = str_repeat(' ', NFeCorrectionQueryInterpreter::MAX_BYTES).$this->response($p);
        $factory = new CorrectionQueryTestTransport;
        $factory->callback = function () use ($raw): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturn($raw);

            return $soap;
        };
        $out = (new NFeCorrectionQueryClient(new NFeRuntime($factory)))->query($this->configuration(), $this->material(), new DateTimeImmutable, $p, fn (string $hash) => self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hash));
        self::assertSame(NFeCorrectionState::Unknown, $out->result->state);
        self::assertNull($out->responseXml());
        self::assertSame(hash('sha256', $raw), $out->responseHash);
        self::assertSame(strlen($raw), $out->responseBytes);
        self::assertStringNotContainsString($p->prepared->expected->accessKey, print_r($out, true));
        $this->expectException(RuntimeException::class);
        serialize($out);
    }

    public function test_client_queries_real_tools_once_in_a_b_failure_a_without_global_or_certificate_leak(): void
    {
        $factory = new CorrectionQueryTestTransport;
        $client = new NFeCorrectionQueryClient(new NFeRuntime($factory));
        $environment = getenv();
        $globals = [$_ENV, $_SERVER];
        $calls = [];
        foreach ([['11222333000181', 2, false], ['22222222000122', 1, true], ['11222333000181', 2, false]] as [$issuer, $env, $fail]) {
            $p = $this->prepared($issuer, $env);
            $raw = " \n".$this->soap($this->response($p))." \n";
            $boundary = null;
            $factory->callback = function (Certificate $certificate) use ($issuer, $env, $fail, $raw, &$boundary, &$calls): SoapInterface {
                self::assertSame($issuer, $certificate->getCnpj());
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects(self::once())->method('send')->willReturnCallback(function ($url, $method, $action, $version, $parameters, $namespaces, $request) use ($issuer, $env, $fail, $raw, &$boundary, &$calls): string {
                    self::assertSame('nfeConsultaNF', $method);
                    self::assertSame(hash('sha256', $parameters['nfeDadosMsg']), $boundary);
                    self::assertStringContainsString('<tpAmb>'.$env.'</tpAmb>', $request);
                    self::assertStringNotContainsString('envEvento', $request);
                    $calls[] = $issuer;
                    if ($fail) {
                        throw new \LogicException('do-not-leak-query-secret');
                    }

                    return $raw;
                });

                return $soap;
            };
            $r = $client->query($this->configuration($issuer, $env), $this->material($issuer), new DateTimeImmutable, $p, static function (string $hash) use (&$boundary): void {
                self::assertNull($boundary);
                $boundary = $hash;
            });
            self::assertSame($fail ? NFeCorrectionState::Unknown : NFeCorrectionState::Registered, $r->result->state, $r->result->reason);
            self::assertSame($fail ? null : $raw, $r->responseXml());
            self::assertSame($fail ? null : hash('sha256', $raw), $r->responseHash);
            self::assertSame($fail ? null : strlen($raw), $r->responseBytes);
            self::assertStringNotContainsString('do-not-leak', print_r($r, true));
            self::assertStringNotContainsString('retConsSitNFe', json_encode($r, JSON_THROW_ON_ERROR));
        }
        self::assertSame(['11222333000181', '22222222000122', '11222333000181'], $calls);
        self::assertCount(3, array_unique($factory->directories));
        foreach ($factory->directories as $dir) {
            self::assertDirectoryDoesNotExist($dir);
        }
        self::assertSame($environment, getenv());
        self::assertSame($globals, [$_ENV, $_SERVER]);
    }

    public function test_guard_veto_propagates_without_soap_and_current_query_certificate_may_rotate(): void
    {
        $p = $this->prepared();
        $factory = new CorrectionQueryTestTransport;
        $factory->callback = function (): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::never())->method('send');

            return $soap;
        };
        $error = new \LogicException('origin-revoked');
        try {
            (new NFeCorrectionQueryClient(new NFeRuntime($factory)))->query($this->configuration(), $this->material(), new DateTimeImmutable, $p, static function (string $hash) use ($error): void {
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hash);
                throw $error;
            });
            self::fail('Guard veto swallowed');
        } catch (\LogicException $caught) {
            self::assertSame($error, $caught);
        }
        foreach ($factory->directories as $dir) {
            self::assertDirectoryDoesNotExist($dir);
        }
    }
}

final class CorrectionQueryTestTransport implements SoapTransportFactory
{
    public array $directories = [];

    public ?\Closure $callback = null;

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $this->directories[] = $temporaryDirectory;

        return ($this->callback)($certificate);
    }
}
