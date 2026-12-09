<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFeEmissionClient;
use sabbajohn\FiscalCore\Runtime\NFeEmissionPreparer;
use sabbajohn\FiscalCore\Runtime\NFeOperationState;
use sabbajohn\FiscalCore\Runtime\NFePreparedEmission;
use sabbajohn\FiscalCore\Runtime\NFeResponseInterpreter;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\OperationTools;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;
use Tests\Support\NFeEmissionFixture as F;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeEmissionFixture.php';

final class NFeEmissionClientTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    public function test_real_tools_transmit_exact_prepared_batch_after_guard_once_and_preserve_raw_evidence(): void
    {
        $material = $this->material();
        $prepared = $this->prepared($material);
        $order = [];
        $xml = str_replace('><', ">\n<", $this->response($prepared));
        $factory = new EmissionTestTransportFactory(function (Certificate $certificate) use ($prepared, $xml, &$order): SoapInterface {
            $order[] = 'bootstrap';
            self::assertSame($prepared->signerFingerprint, openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256'));
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturnCallback(function ($url, $method, $action, $version, $parameters, $namespaces, $request) use ($prepared, $xml, &$order): string {
                $order[] = 'soap';
                self::assertSame(['bootstrap', 'guard', 'soap'], $order);
                self::assertSame('nfeAutorizacaoLote', $method);
                self::assertSame($prepared->requestHash, hash('sha256', $parameters['nfeDadosMsg']));
                self::assertStringContainsString('<idLote>000000000000042</idLote><indSinc>1</indSinc>', $request);
                self::assertStringContainsString($prepared->signedXml(), $request);

                return $xml;
            });

            return $soap;
        });
        $client = new NFeEmissionClient(new NFeRuntime($factory));
        $result = $client->transmit(F::configuration(), $material, new DateTimeImmutable, $prepared, static function (string $requestHash) use ($prepared, &$order): void {
            self::assertSame($prepared->requestHash, $requestHash);
            $order[] = 'guard';
        });
        self::assertSame(NFeOperationState::Authorized, $result->result->state);
        self::assertSame($xml, $result->responseXml());
        self::assertSame(hash('sha256', $xml), $result->responseHash);
        self::assertSame(strlen($xml), $result->responseBytes);
        self::assertStringNotContainsString(F::key(), json_encode($result, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('<retEnviNFe', print_r($result, true));
        self::assertDirectoryDoesNotExist($factory->directories[0]);
        $this->expectException(RuntimeException::class);
        serialize($result);
    }

    public function test_guard_failure_propagates_and_does_not_call_soap_or_return_a_transport_outcome(): void
    {
        $material = $this->material();
        $factory = new EmissionTestTransportFactory(function (): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::never())->method('send');

            return $soap;
        });
        $failure = new \LogicException('current_origin_or_fence_revoked');
        try {
            (new NFeEmissionClient(new NFeRuntime($factory)))->transmit(F::configuration(), $material, new DateTimeImmutable,
                $this->prepared($material), static function () use ($failure): void {
                    throw $failure;
                });
            self::fail('Guard refusal swallowed');
        } catch (\LogicException $e) {
            self::assertSame($failure, $e);
        }
        self::assertDirectoryDoesNotExist($factory->directories[0]);
    }

    public function test_transport_failure_after_marker_is_unknown_without_retry_and_next_tenant_still_succeeds(): void
    {
        $a = $this->material();
        $b = $this->material('11444777000161');
        $seen = [];
        $guarded = [];
        $factory = new EmissionTestTransportFactory(static function (): SoapInterface {
            throw new \LogicException;
        });
        $client = new NFeEmissionClient(new NFeRuntime($factory));
        $environment = getenv();
        foreach ([['11222333000181', 2, $a, true], ['11444777000161', 1, $b, false], ['11222333000181', 2, $a, false]] as [$issuer, $env, $material, $fail]) {
            $prepared = $this->prepared($material, $issuer, $env);
            $factory->callback = function (Certificate $certificate) use ($issuer, $prepared, $fail, &$seen): SoapInterface {
                self::assertSame($issuer, $certificate->getCnpj());
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects(self::once())->method('send')->willReturnCallback(function () use ($issuer, $prepared, $fail, &$seen): string {
                    $seen[] = $issuer;
                    if ($fail) {
                        throw new \LogicException('do-not-leak-password-or-provider-url');
                    }

                    return $this->response($prepared);
                });

                return $soap;
            };
            $result = $client->transmit(F::configuration($issuer, $env), $material, new DateTimeImmutable, $prepared,
                static function () use ($issuer, &$guarded): void {
                    $guarded[] = $issuer;
                });
            self::assertSame($fail ? NFeOperationState::Unknown : NFeOperationState::Authorized, $result->result->state);
            if ($fail) {
                self::assertSame('transport_outcome_unknown', $result->result->reason);
                self::assertNull($result->responseXml());
                self::assertNull($result->responseHash);
                self::assertNull($result->responseBytes);
                self::assertStringNotContainsString('do-not-leak', json_encode($result, JSON_THROW_ON_ERROR));
            }
        }
        self::assertSame(['11222333000181', '11444777000161', '11222333000181'], $seen);
        self::assertSame($seen, $guarded);
        self::assertCount(3, array_unique($factory->directories));
        foreach ($factory->directories as $directory) {
            self::assertDirectoryDoesNotExist($directory);
        }
        self::assertSame($environment, getenv());
    }

    public function test_prepared_signer_configuration_and_schema_mismatch_fail_before_guard_or_transport(): void
    {
        $a = $this->material();
        $otherCertificate = $this->material();
        $prepared = $this->prepared($a);
        $factory = new EmissionTestTransportFactory(static function (): SoapInterface {
            self::fail('Transport created');
        });
        $client = new NFeEmissionClient(new NFeRuntime($factory));
        $otherSchema = new NFeConfiguration('11222333000181', 'EMPRESA SINTETICA', 'SP', 2, 55, 'PL_010_V1.21', '4.00');
        $otherName = new NFeConfiguration('11222333000181', 'OUTRO NOME', 'SP', 2, 55, 'PL_010_V1.30', '4.00');
        foreach ([[F::configuration(), $otherCertificate], [F::configuration('11444777000161'), $a], [F::configuration(environment: 1), $a], [$otherSchema, $a], [$otherName, $a]] as [$configuration, $material]) {
            try {
                $client->transmit($configuration, $material, new DateTimeImmutable, $prepared, static function (): void {
                    self::fail('Guard called');
                });
                self::fail('Mismatched material/configuration accepted');
            } catch (RuntimeException $e) {
                self::assertContains($e->getMessage(), ['Prepared NFe signer does not match material.', 'Expected document does not match operation configuration.', 'Prepared NFe schema does not match configuration.', 'Prepared NFe issuer name does not match configuration.']);
            }
        }
        self::assertSame([], $factory->directories);
    }

    public function test_prepared_submission_cannot_be_repeated_with_same_tools_instance(): void
    {
        $material = $this->material();
        $prepared = $this->prepared($material);
        $guards = 0;
        $factory = new EmissionTestTransportFactory(function () use ($prepared): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturn($this->response($prepared));

            return $soap;
        });
        (new NFeRuntime($factory))->execute(F::configuration(), $material, new DateTimeImmutable, function (OperationTools $tools) use ($prepared, &$guards): void {
            $guard = static function () use (&$guards): void {
                $guards++;
            };
            $tools->submitPrepared($prepared, $guard);
            try {
                $tools->submitPrepared($prepared, $guard);
                self::fail('Submission repeated');
            } catch (RuntimeException $e) {
                self::assertSame('Prepared submission already attempted in this operation.', $e->getMessage());
            }
        });
        self::assertSame(1, $guards);
    }

    public function test_automatic_contingency_cannot_change_prepared_identity_before_guard(): void
    {
        $material = $this->material();
        $prepared = $this->prepared($material);
        $guards = 0;
        $factory = new EmissionTestTransportFactory(function (): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::never())->method('send');

            return $soap;
        });
        try {
            (new NFeRuntime($factory))->execute(F::configuration(), $material, new DateTimeImmutable, function (OperationTools $tools) use ($prepared, &$guards): void {
                $tools->contingency->activate('SP', 'Teste sintetico de identidade congelada', 'SVCAN');
                $tools->submitPrepared($prepared, static function () use (&$guards): void {
                    $guards++;
                });
            });
            self::fail('Automatic rewrite accepted');
        } catch (RuntimeException $e) {
            self::assertSame('NFe request differs from prepared bytes.', $e->getMessage());
        }
        self::assertSame(0, $guards);
        self::assertDirectoryDoesNotExist($factory->directories[0]);
    }

    public function test_http_success_or_oversized_response_cannot_authorize_and_raw_data_stays_bounded(): void
    {
        $material = $this->material();
        $prepared = $this->prepared($material);
        foreach (['<html>HTTP200</html>', str_repeat('x', NFeResponseInterpreter::MAX_BYTES + 1), str_repeat(' ', NFeResponseInterpreter::MAX_BYTES + 1).$this->response($prepared)] as $raw) {
            $factory = new EmissionTestTransportFactory(function () use ($raw): SoapInterface {
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects(self::once())->method('send')->willReturn($raw);

                return $soap;
            });
            $result = (new NFeEmissionClient(new NFeRuntime($factory)))->transmit(F::configuration(), $material, new DateTimeImmutable,
                $prepared, static function (): void {});
            self::assertSame(NFeOperationState::Unknown, $result->result->state);
            self::assertSame('response_invalid', $result->result->reason);
            self::assertSame(hash('sha256', $raw), $result->responseHash);
            self::assertSame(strlen($raw), $result->responseBytes);
            self::assertSame(strlen($raw) <= NFeResponseInterpreter::MAX_BYTES ? $raw : null, $result->responseXml());
            self::assertDirectoryDoesNotExist($factory->directories[0]);
        }
    }

    private function prepared(PfxMaterial $material, string $issuer = '11222333000181', int $env = 2): NFePreparedEmission
    {
        return (new NFeEmissionPreparer)->prepare(F::configuration($issuer, $env), $material, new DateTimeImmutable,
            F::xml($issuer, $env), F::key($issuer), '000000000000042', true);
    }

    private function material(string $issuer = '11222333000181'): PfxMaterial
    {
        $file = \TestCertificateFile::create('Emission client test', 'do-not-leak', $issuer);
        $this->files[] = $file['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    }

    private function response(NFePreparedEmission $prepared): string
    {
        return '<retEnviNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>'.$prepared->expected->environment.'</tpAmb>'
            .'<verAplic>SP_TEST</verAplic><cStat>104</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF><dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto>'
            .'<protNFe versao="4.00"><infProt><tpAmb>'.$prepared->expected->environment.'</tpAmb><verAplic>SP_TEST</verAplic>'
            .'<chNFe>'.$prepared->expected->accessKey.'</chNFe><dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto><nProt>135260000000001</nProt>'
            .'<digVal>'.$prepared->expected->digestValue.'</digVal><cStat>100</cStat><xMotivo>Fixture sintetica</xMotivo></infProt></protNFe></retEnviNFe>';
    }
}

final class EmissionTestTransportFactory implements SoapTransportFactory
{
    public array $directories = [];

    public function __construct(public \Closure $callback) {}

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $this->directories[] = $temporaryDirectory;

        return ($this->callback)($certificate);
    }
}
