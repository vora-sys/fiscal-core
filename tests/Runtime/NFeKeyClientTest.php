<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Certificate;
use NFePHP\Common\Keys;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFeExpectedDocument;
use sabbajohn\FiscalCore\Runtime\NFeKeyClient;
use sabbajohn\FiscalCore\Runtime\NFeOperationState;
use sabbajohn\FiscalCore\Runtime\NFeReceiptClient;
use sabbajohn\FiscalCore\Runtime\NFeResponseInterpreter;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;

require_once __DIR__.'/../Support/TestCertificateFile.php';

final class NFeKeyClientTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    public function test_key_query_uses_real_tools_once_with_explicit_identity_and_raw_evidence_in_a_b_failure_a(): void
    {
        $a = $this->material('11111111000111');
        $b = $this->material('22222222000122');
        $factory = new KeyTestTransportFactory;
        $client = new NFeKeyClient(new NFeRuntime($factory));
        $calls = [];
        $environment = getenv();
        $globals = [$_ENV, $_SERVER];
        foreach ([['11111111000111', 2, $a, false], ['22222222000122', 1, $b, true], ['11111111000111', 2, $a, false]] as [$document, $env, $material, $fail]) {
            $expected = $this->expected($document, $env);
            $boundaryHash = null;
            // Preserve leading/trailing bytes and interior whitespace exactly as returned.
            $raw = " \n".$this->response($expected)." \n";
            $factory->callback = function (Certificate $certificate) use ($document, $env, $expected, $raw, $fail, &$calls, &$boundaryHash): SoapInterface {
                self::assertSame($document, $certificate->getCnpj());
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects(self::once())->method('send')->willReturnCallback(function ($url, $method, $action, $version, $parameters, $namespaces, $request) use ($document, $env, $expected, $raw, $fail, &$calls, &$boundaryHash): string {
                    $calls[] = $document;
                    self::assertSame(hash('sha256', $parameters['nfeDadosMsg']), $boundaryHash);
                    self::assertSame('nfeConsultaNF', $method);
                    self::assertStringContainsString('<tpAmb>'.$env.'</tpAmb>', $request);
                    self::assertStringContainsString('<chNFe>'.$expected->accessKey.'</chNFe>', $request);
                    self::assertStringContainsString('<xServ>CONSULTAR</xServ>', $request);
                    self::assertStringNotContainsString('enviNFe', $request);
                    if ($fail) {
                        throw new \LogicException('do-not-leak-transport-secret');
                    }

                    return $raw;
                });

                return $soap;
            };
            $result = $client->query($this->configuration($document, $env), $material, new DateTimeImmutable, $expected, static function (string $hash) use (&$boundaryHash): void {
                self::assertNull($boundaryHash);
                $boundaryHash = $hash;
            });
            self::assertSame($fail ? NFeOperationState::Unknown : NFeOperationState::Authorized, $result->result->state);
            self::assertSame($fail ? null : $raw, $result->responseXml());
            self::assertSame($fail ? null : hash('sha256', $raw), $result->responseHash);
            self::assertSame($fail ? null : strlen($raw), $result->responseBytes);
            self::assertSame($fail, $result->result->requiresReconciliation());
            self::assertStringNotContainsString('do-not-leak', json_encode($result, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('retConsSitNFe', json_encode($result, JSON_THROW_ON_ERROR));
            if (! $fail) {
                self::assertSame('135260000000001', $result->result->protocol);
            }
        }
        self::assertSame(['11111111000111', '22222222000122', '11111111000111'], $calls);
        self::assertCount(3, array_unique($factory->directories));
        foreach ($factory->directories as $directory) {
            self::assertDirectoryDoesNotExist($directory);
        }
        self::assertSame($environment, getenv());
        self::assertSame($globals, [$_ENV, $_SERVER]);
    }

    public function test_invalid_identity_environment_uf_or_model_stops_before_material_and_transport(): void
    {
        $factory = new KeyTestTransportFactory;
        $client = new NFeKeyClient(new NFeRuntime($factory));
        $invalid = new PfxMaterial(new SecretValue('invalid'), new SecretValue('secret'));
        $nfce = new NFeConfiguration('11111111000111', 'Synthetic', 'SP', 2, 65, 'PL_010_V1.30', '4.00', new SecretValue('csc'), '1', '300');
        foreach ([
            [$this->configuration(), $this->expected('22222222000122')],
            [$this->configuration(), $this->expected('11111111000111', 1)],
            [new NFeConfiguration('11111111000111', 'Synthetic', 'AM', 2, 55, 'PL_010_V1.30', '4.00'), $this->expected()],
            [$nfce, new NFeExpectedDocument(Keys::build(35, 26, 11, '11111111000111', 65, 1, 1, 1, '87654321'), 2, base64_encode(sha1('synthetic', true)))],
        ] as [$configuration, $expected]) {
            try {
                $client->query($configuration, $invalid, new DateTimeImmutable, $expected);
                self::fail('Invalid query accepted');
            } catch (RuntimeException $error) {
                self::assertContains($error->getMessage(), ['Expected document does not match operation configuration.', 'Invalid NFe key query.']);
            }
        }
        self::assertSame([], $factory->directories);
    }

    public function test_key_interpreter_checks_schema_root_and_protocol_identity_environment_digest_and_status(): void
    {
        $expected = $this->expected();
        $other = $this->expected('22222222000122');
        $base = $this->response($expected);
        $parser = new NFeResponseInterpreter('PL_010_V1.30');
        self::assertSame(NFeOperationState::Authorized, $parser->key($base, $expected)->state);
        self::assertSame(NFeOperationState::Authorized, $parser->key(str_replace('>100<', '>150<', $base), $expected)->state);
        self::assertSame(NFeOperationState::Denied, $parser->key(str_replace('>100<', '>110<', $base), $expected)->state);
        $protocol = substr($base, strpos($base, '<protNFe'), strpos($base, '</protNFe>') + strlen('</protNFe>') - strpos($base, '<protNFe'));
        $payload = $this->payload($expected, '100');
        $cases = [
            [str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $base), 'response_environment_mismatch'],
            [str_replace($expected->accessKey, $other->accessKey, $base), 'response_key_mismatch'],
            [str_replace($protocol, str_replace($expected->accessKey, $other->accessKey, $protocol), $base), 'protocol_key_mismatch'],
            [str_replace($protocol, str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $protocol), $base), 'protocol_environment_mismatch'],
            [str_replace($expected->digestValue, base64_encode(sha1('other', true)), $base), 'protocol_digest_mismatch'],
            [str_replace($protocol, str_replace('>100<', '>150<', $protocol), $base), 'query_protocol_status_mismatch'],
            [str_replace('<digVal>'.$expected->digestValue.'</digVal>', '', $base), 'protocol_evidence_incomplete'],
            [str_replace('<nProt>135260000000001</nProt>', '', $base), 'protocol_evidence_incomplete'],
            [str_replace($protocol, '', $base), 'query_protocol_missing_or_ambiguous'],
            [str_replace($protocol, $protocol.$protocol, $base), 'response_invalid'],
            [str_replace('NFeConsultaProtocolo4', 'NFeRetAutorizacao4', $base), 'response_invalid'],
            [str_replace('</s:Body>', '<extra/>'.'</s:Body>', $base), 'response_invalid'],
            [str_replace('<retConsSitNFe', '<retEnviNFe', str_replace('</retConsSitNFe>', '</retEnviNFe>', $base)), 'response_invalid'],
            [str_replace('<cUF>35</cUF>', '', $base), 'response_invalid'],
            [str_replace('<cUF>35</cUF>', '<cUF>43</cUF>', $base), 'response_uf_mismatch'],
            ['<!DOCTYPE x [<!ENTITY ext SYSTEM "file:///etc/passwd">]>'.$payload, 'response_invalid'],
            [str_repeat(' ', NFeResponseInterpreter::MAX_BYTES).$base, 'response_invalid'],
            ['<html>HTTP200</html>', 'response_invalid'],
        ];
        foreach ($cases as [$xml, $reason]) {
            $result = $parser->key($xml, $expected);
            self::assertSame(NFeOperationState::Unknown, $result->state, $reason);
            self::assertSame($reason, $result->reason);
            self::assertTrue($result->requiresReconciliation());
            self::assertNull($result->protocol);
        }
    }

    public function test_not_found_duplicates_cancellation_and_request_rejections_never_become_document_rejections_or_authorizations(): void
    {
        $expected = $this->expected();
        $parser = new NFeResponseInterpreter('PL_010_V1.30');
        foreach (['101', '135', '204', '217', '539', '999', '215'] as $status) {
            $xml = $this->payload($expected, $status, false);
            $result = $parser->key($xml, $expected);
            self::assertSame(NFeOperationState::Unknown, $result->state);
            self::assertSame('query_state_requires_reconciliation', $result->reason);
            self::assertTrue($result->requiresReconciliation());
            self::assertNull($result->rejectionScope);
            self::assertNull($result->protocol);
        }
    }

    public function test_oversized_raw_query_keeps_only_hash_and_size_and_cannot_be_serialized(): void
    {
        $factory = new KeyTestTransportFactory;
        $raw = str_repeat(' ', NFeResponseInterpreter::MAX_BYTES).$this->response($this->expected());
        $factory->callback = function () use ($raw): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturn($raw);

            return $soap;
        };
        $result = (new NFeKeyClient(new NFeRuntime($factory)))->query($this->configuration(), $this->material('11111111000111'), new DateTimeImmutable, $this->expected());
        self::assertSame(NFeOperationState::Unknown, $result->result->state);
        self::assertSame('response_invalid', $result->result->reason);
        self::assertNull($result->responseXml());
        self::assertSame(hash('sha256', $raw), $result->responseHash);
        self::assertSame(strlen($raw), $result->responseBytes);
        self::assertStringNotContainsString('retConsSitNFe', print_r($result, true));
        $this->expectException(RuntimeException::class);
        serialize($result);
    }

    public function test_key_and_receipt_guard_veto_propagates_without_soap_and_always_cleans_operation(): void
    {
        $factory = new KeyTestTransportFactory;
        $factory->callback = function (): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::never())->method('send');

            return $soap;
        };
        $runtime = new NFeRuntime($factory);
        $material = $this->material('11111111000111');
        $error = new \LogicException('origin-revoked');
        $hashes = [];
        $guard = static function (string $hash) use ($error, &$hashes): void {
            $hashes[] = $hash;
            throw $error;
        };
        foreach (['key', 'receipt'] as $query) {
            try {
                if ($query === 'key') {
                    (new NFeKeyClient($runtime))->query($this->configuration(), $material, new DateTimeImmutable, $this->expected(), $guard);
                } else {
                    (new NFeReceiptClient($runtime))->observe($this->configuration(), $material, new DateTimeImmutable, $this->expected(), '351000000000001', $guard);
                }
                self::fail('Query guard veto swallowed');
            } catch (\LogicException $caught) {
                self::assertSame($error, $caught);
            }
        }
        self::assertCount(2, array_unique($hashes));
        foreach ($hashes as $hash) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hash);
        }
        foreach ($factory->directories as $directory) {
            self::assertDirectoryDoesNotExist($directory);
        }
    }

    private function configuration(string $document = '11111111000111', int $environment = 2): NFeConfiguration
    {
        return new NFeConfiguration($document, 'Synthetic', 'SP', $environment, 55, 'PL_010_V1.30', '4.00');
    }

    private function expected(string $document = '11111111000111', int $environment = 2): NFeExpectedDocument
    {
        return new NFeExpectedDocument(Keys::build(35, 26, 11, $document, 55, 1, 1, 1, '87654321'), $environment, base64_encode(sha1('synthetic', true)));
    }

    private function material(string $document): PfxMaterial
    {
        $file = \TestCertificateFile::create('Key query test', 'do-not-leak', $document);
        $this->files[] = $file['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    }

    private function response(NFeExpectedDocument $expected): string
    {
        return '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body>'
            .'<nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeConsultaProtocolo4">'
            .$this->payload($expected, '100').'</nfeResultMsg></s:Body></s:Envelope>';
    }

    private function payload(NFeExpectedDocument $expected, string $status, bool $withProtocol = true): string
    {
        return '<retConsSitNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>'.$expected->environment.'</tpAmb>'
            .'<verAplic>SP_TEST</verAplic><cStat>'.$status.'</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF>'
            .'<dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto><chNFe>'.$expected->accessKey.'</chNFe>'
            .($withProtocol ? '<protNFe versao="4.00"><infProt><tpAmb>'.$expected->environment.'</tpAmb>'
                .'<verAplic>SP_TEST</verAplic><chNFe>'.$expected->accessKey.'</chNFe><dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto>'
                .'<nProt>135260000000001</nProt><digVal>'.$expected->digestValue.'</digVal><cStat>'.$status.'</cStat>'
                .'<xMotivo>Fixture sintetica</xMotivo></infProt></protNFe>' : '').'</retConsSitNFe>';
    }
}

final class KeyTestTransportFactory implements SoapTransportFactory
{
    public array $directories = [];

    public ?\Closure $callback = null;

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $this->directories[] = $temporaryDirectory;

        return ($this->callback)($certificate);
    }
}
