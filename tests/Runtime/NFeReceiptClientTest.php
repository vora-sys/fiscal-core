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
use sabbajohn\FiscalCore\Runtime\NFeOperationState;
use sabbajohn\FiscalCore\Runtime\NFeReceiptClient;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;

require_once __DIR__.'/../Support/TestCertificateFile.php';

final class NFeReceiptClientTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    public function test_real_tools_queries_once_per_execution_with_own_identity_and_cleans_after_timeout_in_a_b_a(): void
    {
        $a = $this->material('11111111000111');
        $b = $this->material('22222222000122');
        $calls = [];
        $factory = new ReceiptTestTransportFactory(function (Certificate $certificate): SoapInterface {
            // Filled below with the per-operation expectation; never calls the network.
            throw new \LogicException('Test callback not configured');
        });
        $client = new NFeReceiptClient(new NFeRuntime($factory));
        $environment = getenv();
        $globals = [$_ENV, $_SERVER];
        foreach ([['11111111000111', 2, $a, false], ['22222222000122', 1, $b, true], ['11111111000111', 2, $a, false]] as [$document, $env, $material, $fail]) {
            $expected = $this->expected($document, $env);
            $receipt = $document === '11111111000111' ? '351000000000001' : '351000000000002';
            $factory->callback = function (Certificate $certificate) use ($expected, $document, $env, $receipt, $fail, &$calls): SoapInterface {
                self::assertSame($document, $certificate->getCnpj());
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects(self::once())->method('send')->willReturnCallback(function ($url, $method, $action, $version, $parameters, $namespaces, $request) use ($expected, $document, $env, $receipt, $fail, &$calls): string {
                    $calls[] = $document;
                    self::assertStringContainsString('<tpAmb>'.$env.'</tpAmb>', $request);
                    self::assertStringContainsString('<nRec>'.$receipt.'</nRec>', $request);
                    self::assertSame('nfeRetAutorizacaoLote', $method);
                    self::assertStringNotContainsString('enviNFe', $request);
                    if ($fail) {
                        throw new \LogicException('do-not-leak-credential-or-url');
                    }

                    return $this->authorized($expected, $receipt);
                });

                return $soap;
            };
            $result = $client->query($this->configuration($document, $env), $material, new DateTimeImmutable, $expected, $receipt);
            self::assertSame($fail ? NFeOperationState::Unknown : NFeOperationState::Authorized, $result->state);
            if ($fail) {
                self::assertSame('transport_outcome_unknown', $result->reason);
                self::assertStringNotContainsString('do-not-leak', json_encode($result, JSON_THROW_ON_ERROR));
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

    public function test_identity_mismatch_receipt_and_nfc_e_are_refused_before_material_or_transport(): void
    {
        $factory = new ReceiptTestTransportFactory(static function (): SoapInterface {
            self::fail('Transport must not be created');
        });
        $client = new NFeReceiptClient(new NFeRuntime($factory));
        $badMaterial = new PfxMaterial(new SecretValue('not-a-pfx'), new SecretValue('secret'));
        $base = $this->configuration('11111111000111', 2);
        $otherUf = new NFeConfiguration('11111111000111', 'Synthetic', 'AM', 2, 55, 'PL_010_V1.30', '4.00');
        $nfce = new NFeConfiguration('11111111000111', 'Synthetic', 'SP', 2, 65, 'PL_010_V1.30', '4.00', new SecretValue('csc'), '1', '300');
        $nfceExpected = new NFeExpectedDocument(Keys::build(35, 26, 11, '11111111000111', 65, 1, 1, 1, '87654321'), 2, base64_encode(sha1('synthetic', true)));
        foreach ([
            [$base, $this->expected('22222222000122', 2), '351000000000001'],
            [$base, $this->expected('11111111000111', 1), '351000000000001'],
            [$otherUf, $this->expected('11111111000111', 2), '351000000000001'],
            [$base, $this->expected('11111111000111', 2), 'bad-receipt'],
            [$nfce, $nfceExpected, '351000000000001'],
            [$nfce, $this->expected('11111111000111', 2), '351000000000001'],
        ] as [$config, $expected, $receipt]) {
            try {
                $client->query($config, $badMaterial, new DateTimeImmutable, $expected, $receipt);
                self::fail('Invalid request accepted');
            } catch (RuntimeException $e) {
                self::assertContains($e->getMessage(), ['Expected document does not match operation configuration.', 'Invalid NFe receipt query.']);
            }
        }
        self::assertSame([], $factory->directories);
    }

    public function test_malformed_http_success_is_unknown_and_invalid_pfx_remains_a_bootstrap_failure(): void
    {
        $factory = new ReceiptTestTransportFactory(function (): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturn('<html>HTTP200</html>');

            return $soap;
        });
        $client = new NFeReceiptClient(new NFeRuntime($factory));
        $config = $this->configuration('11111111000111', 2);
        $expected = $this->expected('11111111000111', 2);
        $result = $client->query($config, $this->material('11111111000111'), new DateTimeImmutable, $expected, '351000000000001');
        self::assertSame(NFeOperationState::Unknown, $result->state);
        self::assertSame('response_invalid', $result->reason);
        $this->expectException(RuntimeException::class);
        $client->query($config, new PfxMaterial(new SecretValue('invalid'), new SecretValue('do-not-leak')), new DateTimeImmutable, $expected, '351000000000001');
    }

    public function test_observe_preserves_exact_receipt_response_and_oversize_hash_without_exposing_xml(): void
    {
        $expected = $this->expected('11111111000111', 2);
        $receipt = '351000000000001';
        $xml = $this->authorized($expected, $receipt);
        $material = $this->material('11111111000111');
        foreach ([" \n".$xml." \n", str_repeat(' ', 1048576).$xml, null] as $raw) {
            $factory = new ReceiptTestTransportFactory(function () use ($raw): SoapInterface {
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects(self::once())->method('send')->willReturnCallback(static function () use ($raw): string {
                    if ($raw === null) {
                        throw new \LogicException('do-not-leak');
                    }

                    return $raw;
                });

                return $soap;
            });
            $observation = (new NFeReceiptClient(new NFeRuntime($factory)))->observe($this->configuration('11111111000111', 2), $material, new DateTimeImmutable, $expected, $receipt);
            $bounded = $raw !== null && strlen($raw) <= 1048576;
            self::assertSame($bounded ? NFeOperationState::Authorized : NFeOperationState::Unknown, $observation->result->state);
            self::assertSame($bounded ? $raw : null, $observation->responseXml());
            self::assertSame($raw === null ? null : hash('sha256', $raw), $observation->responseHash);
            self::assertSame($raw === null ? null : strlen($raw), $observation->responseBytes);
            self::assertStringNotContainsString('retConsReciNFe', json_encode($observation, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('retConsReciNFe', print_r($observation, true));
        }
    }

    private function configuration(string $document, int $env): NFeConfiguration
    {
        return new NFeConfiguration($document, 'Synthetic', 'SP', $env, 55, 'PL_010_V1.30', '4.00');
    }

    private function expected(string $document, int $env): NFeExpectedDocument
    {
        return new NFeExpectedDocument(Keys::build(35, 26, 11, $document, 55, 1, 1, 1, '87654321'), $env, base64_encode(sha1('synthetic', true)));
    }

    private function material(string $document): PfxMaterial
    {
        $file = \TestCertificateFile::create('Receipt test', 'do-not-leak', $document);
        $this->files[] = $file['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    }

    private function authorized(NFeExpectedDocument $expected, string $receipt): string
    {
        return '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body>'
            .'<nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeRetAutorizacao4">'
            .'<retConsReciNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>'.$expected->environment.'</tpAmb>'
            .'<verAplic>SP_TEST</verAplic><nRec>'.$receipt.'</nRec><cStat>104</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF>'
            .'<dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto><protNFe versao="4.00"><infProt>'
            .'<tpAmb>'.$expected->environment.'</tpAmb><verAplic>SP_TEST</verAplic><chNFe>'.$expected->accessKey.'</chNFe>'
            .'<dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto><nProt>135260000000001</nProt><digVal>'.$expected->digestValue.'</digVal>'
            .'<cStat>100</cStat><xMotivo>Fixture sintetica</xMotivo></infProt></protNFe></retConsReciNFe></nfeResultMsg></s:Body></s:Envelope>';
    }
}

final class ReceiptTestTransportFactory implements SoapTransportFactory
{
    public array $directories = [];

    public function __construct(public \Closure $callback) {}

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $this->directories[] = $temporaryDirectory;

        return ($this->callback)($certificate);
    }
}
