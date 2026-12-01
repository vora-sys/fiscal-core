<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeCancellationPreparer;
use sabbajohn\FiscalCore\Runtime\NFeCancellationQueryClient;
use sabbajohn\FiscalCore\Runtime\NFeCancellationQueryInterpreter;
use sabbajohn\FiscalCore\Runtime\NFeCancellationState;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFePreparedCancellation;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;
use Tests\Support\NFeCancellationFixture as F;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeCancellationFixture.php';

final class NFeCancellationQueryTest extends TestCase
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
        $file = \TestCertificateFile::create('Cancellation query', 'do-not-leak', $issuer);
        $this->files[] = $file['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    }

    private function prepared(string $issuer = '11222333000181', int $environment = 2): NFePreparedCancellation
    {
        return (new NFeCancellationPreparer)->prepare($this->configuration($issuer, $environment), $this->material($issuer), new DateTimeImmutable, F::request($issuer, $environment));
    }

    private function response(NFePreparedCancellation $p, string $queryStatus = '101', string $eventStatus = '135'): string
    {
        $r = $p->expected;
        $dom = new \DOMDocument;
        $dom->loadXML(F::response($r, $eventStatus));
        $event = $dom->getElementsByTagName('retEvento')->item(0);

        return '<retConsSitNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>'.$r->environment.'</tpAmb><verAplic>SP_TEST</verAplic><cStat>'.$queryStatus.'</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF><dhRecbto>'.$r->occurredAt.'</dhRecbto><chNFe>'.$r->accessKey.'</chNFe><procEventoNFe versao="1.00">'.$p->signedXml().$dom->saveXML($event).'</procEventoNFe></retConsSitNFe>';
    }

    private function soap(string $xml, string $namespace = 'http://www.w3.org/2003/05/soap-envelope'): string
    {
        return '<s:Envelope xmlns:s="'.$namespace.'"><s:Body><nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeConsultaProtocolo4">'.$xml.'</nfeResultMsg></s:Body></s:Envelope>';
    }

    public function test_query_confirms_only_exact_signed_event_with_135_or_155_and_keeps_protocols_separate(): void
    {
        $p = $this->prepared();
        $parser = new NFeCancellationQueryInterpreter($p->schema);
        foreach ([['101', '135'], ['151', '155']] as [$general, $event]) {
            $xml = $this->response($p, $general, $event);
            $prefixed = str_replace(['<retConsSitNFe', '</retConsSitNFe>'], ['<n:retConsSitNFe', '</n:retConsSitNFe>'], $xml);
            $prefixed = str_replace('<s:Envelope ', '<s:Envelope xmlns:n="http://www.portalfiscal.inf.br/nfe" ', $this->soap($prefixed));
            foreach ([$xml, $this->soap($xml), $this->soap($xml, 'http://schemas.xmlsoap.org/soap/envelope/'), $prefixed] as $raw) {
                $r = $parser->interpret($raw, $p);
                self::assertSame(NFeCancellationState::Registered, $r->state, $r->reason);
                self::assertNull($r->batchStatus);
                self::assertSame($event, $r->eventStatus);
                self::assertSame('135260000000002', $r->protocol);
                self::assertNotSame($p->expected->authorizationProtocol, $r->protocol);
                self::assertFalse($r->requiresReconciliation());
            }
        }
    }

    public function test_identity_signature_and_protocol_mutations_are_not_confirmations(): void
    {
        $p = $this->prepared();
        $xml = $this->response($p);
        $parser = new NFeCancellationQueryInterpreter($p->schema);
        $cases = [
            str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $xml),
            str_replace('<cUF>35</cUF>', '<cUF>43</cUF>', $xml),
            str_replace('<procEventoNFe versao="1.00">', '<procEventoNFe versao="2.00">', $xml),
            str_replace('<retEvento versao="1.00">', '<retEvento versao="2.00">', $xml),
            str_replace('<cOrgao>35</cOrgao>', '<cOrgao>43</cOrgao>', $xml),
            str_replace($p->expected->accessKey, F::request('22222222000122')->accessKey, $xml),
            str_replace($p->expected->justification, 'Cancelamento por outro pedido sintetico.', $xml),
            str_replace('<nSeqEvento>1</nSeqEvento>', '<nSeqEvento>2</nSeqEvento>', $xml),
            str_replace('110111', '110110', $xml),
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
            self::assertSame(NFeCancellationState::Unknown, $r->state, $r->reason);
            self::assertTrue($r->requiresReconciliation());
            self::assertNull($r->protocol);
        }
    }

    public function test_general_status_and_event_not_linked_duplicate_or_request_rejection_never_confirm(): void
    {
        $p = $this->prepared();
        $parser = new NFeCancellationQueryInterpreter($p->schema);
        foreach (['100', '150', '110', '217', '573', '999'] as $status) {
            self::assertSame(NFeCancellationState::Unknown, $parser->interpret($this->response($p, $status), $p)->state);
        }
        foreach (['136', '573', '594', '222'] as $event) {
            $r = $parser->interpret($this->response($p, '101', $event), $p);
            self::assertSame(NFeCancellationState::Unknown, $r->state);
            self::assertNull($r->protocol);
        }
        $xml = preg_replace('/<procEventoNFe .*<\/procEventoNFe>/', '', $this->response($p));
        self::assertSame('cancellation_query_event_missing', $parser->interpret($xml, $p)->reason);
    }

    public function test_xml_boundary_rejects_wrong_service_wrapping_xxe_and_size_depth_and_schema(): void
    {
        $p = $this->prepared();
        $xml = $this->response($p);
        $parser = new NFeCancellationQueryInterpreter($p->schema);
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
            self::assertSame('cancellation_query_response_invalid', $parser->interpret($raw, $p)->reason);
        }
        foreach (['../PL_010_V1.30', 'PL_999_V9'] as $schema) {
            try {
                new NFeCancellationQueryInterpreter($schema);
                self::fail('Invalid schema accepted');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_optional_authorization_and_legacy_protocols_must_agree_with_the_retained_event(): void
    {
        $p = $this->prepared();
        $xml = $this->response($p);
        $r = $p->expected;
        $auth = '<protNFe versao="4.00"><infProt><tpAmb>2</tpAmb><verAplic>SP_TEST</verAplic><chNFe>'.$r->accessKey.'</chNFe><dhRecbto>'.$r->occurredAt.'</dhRecbto><nProt>'.$r->authorizationProtocol.'</nProt><cStat>100</cStat><xMotivo>Fixture sintetica</xMotivo></infProt></protNFe>';
        $legacy = '<retCancNFe versao="2.00"><infCanc><tpAmb>2</tpAmb><verAplic>SP_TEST</verAplic><cStat>101</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF><chNFe>'.$r->accessKey.'</chNFe><dhRecbto>'.$r->occurredAt.'</dhRecbto><nProt>135260000000002</nProt></infCanc></retCancNFe>';
        $parser = new NFeCancellationQueryInterpreter($p->schema);
        self::assertSame(NFeCancellationState::Registered, $parser->interpret(str_replace('<procEventoNFe', $auth.$legacy.'<procEventoNFe', $xml), $p)->state);
        foreach ([
            str_replace($r->authorizationProtocol, '135260000000099', $auth),
            str_replace('<cStat>100</cStat>', '<cStat>110</cStat>', $auth),
            str_replace('135260000000002', '135260000000099', $legacy),
            str_replace('<cStat>101</cStat>', '<cStat>151</cStat>', $legacy),
            str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $legacy),
            str_replace('<dhRecbto>'.$r->occurredAt.'</dhRecbto>', '<dhRecbto>2025-01-01T10:00:00-03:00</dhRecbto>', $legacy),
        ] as $extra) {
            $out = $parser->interpret(str_replace('<procEventoNFe', $extra.'<procEventoNFe', $xml), $p);
            self::assertSame(NFeCancellationState::Unknown, $out->state, $out->reason);
            self::assertNull($out->protocol);
        }
        $onlyLegacy = preg_replace('/<procEventoNFe .*<\/procEventoNFe>/', $legacy, $xml);
        self::assertSame('cancellation_query_event_missing', $parser->interpret($onlyLegacy, $p)->reason);
    }

    public function test_unrelated_events_are_not_used_as_cancellation_and_event_count_is_bounded(): void
    {
        $p = $this->prepared();
        $xml = $this->response($p);
        $parser = new NFeCancellationQueryInterpreter($p->schema);
        preg_match('/<procEventoNFe .*<\/procEventoNFe>/', $xml, $matches);
        $other = str_replace('110111', '110110', $matches[0]);
        self::assertSame(NFeCancellationState::Registered, $parser->interpret(str_replace('</retConsSitNFe>', $other.'</retConsSitNFe>', $xml), $p)->state);
        self::assertSame('cancellation_query_event_missing', $parser->interpret(str_replace($matches[0], $other, $xml), $p)->reason);
        $events = '';
        for ($i = 1; $i <= 64; $i++) {
            $events .= str_replace(['<nSeqEvento>1</nSeqEvento>', 'ID110110'.$p->expected->accessKey.'01'], ['<nSeqEvento>'.$i.'</nSeqEvento>', 'ID110110'.$p->expected->accessKey.str_pad((string) $i, 2, '0', STR_PAD_LEFT)], $other);
        }
        self::assertSame('cancellation_query_events_excessive', $parser->interpret(str_replace('</retConsSitNFe>', $events.'</retConsSitNFe>', $xml), $p)->reason);
    }

    public function test_configuration_mismatch_stops_before_current_certificate_and_transport(): void
    {
        $p = $this->prepared();
        $factory = new CancellationQueryTestTransport;
        $client = new NFeCancellationQueryClient(new NFeRuntime($factory));
        $invalid = new PfxMaterial(new SecretValue('invalid'), new SecretValue('secret'));
        foreach ([$this->configuration('22222222000122'), $this->configuration(environment: 1), new NFeConfiguration('11222333000181', 'Synthetic', 'AM', 2, 55, 'PL_010_V1.30', '4.00')] as $cfg) {
            try {
                $client->query($cfg, $invalid, new DateTimeImmutable, $p, fn () => self::fail('Invalid identity reached guard'));
                self::fail('Invalid identity queried');
            } catch (RuntimeException $error) {
                self::assertSame('Cancellation does not match operation configuration.', $error->getMessage());
            }
        }
        self::assertSame([], $factory->directories);
    }

    public function test_oversized_response_retains_only_hash_and_length_and_forbids_serialization(): void
    {
        $p = $this->prepared();
        $raw = str_repeat(' ', NFeCancellationQueryInterpreter::MAX_BYTES).$this->response($p);
        $factory = new CancellationQueryTestTransport;
        $factory->callback = function () use ($raw): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturn($raw);

            return $soap;
        };
        $out = (new NFeCancellationQueryClient(new NFeRuntime($factory)))->query($this->configuration(), $this->material(), new DateTimeImmutable, $p, fn (string $hash) => self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hash));
        self::assertSame(NFeCancellationState::Unknown, $out->result->state);
        self::assertNull($out->responseXml());
        self::assertSame(hash('sha256', $raw), $out->responseHash);
        self::assertSame(strlen($raw), $out->responseBytes);
        self::assertStringNotContainsString($p->expected->accessKey, print_r($out, true));
        $this->expectException(RuntimeException::class);
        serialize($out);
    }

    public function test_client_queries_real_tools_once_in_a_b_failure_a_without_global_or_certificate_leak(): void
    {
        $factory = new CancellationQueryTestTransport;
        $client = new NFeCancellationQueryClient(new NFeRuntime($factory));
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
            self::assertSame($fail ? NFeCancellationState::Unknown : NFeCancellationState::Registered, $r->result->state, $r->result->reason);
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
        $factory = new CancellationQueryTestTransport;
        $factory->callback = function (): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::never())->method('send');

            return $soap;
        };
        $error = new \LogicException('origin-revoked');
        try {
            (new NFeCancellationQueryClient(new NFeRuntime($factory)))->query($this->configuration(), $this->material(), new DateTimeImmutable, $p, static function (string $hash) use ($error): void {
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

final class CancellationQueryTestTransport implements SoapTransportFactory
{
    public array $directories = [];

    public ?\Closure $callback = null;

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $this->directories[] = $temporaryDirectory;

        return ($this->callback)($certificate);
    }
}
