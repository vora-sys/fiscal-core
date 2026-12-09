<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Certificate;
use NFePHP\Common\Signer;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeInvalidationClient;
use sabbajohn\FiscalCore\Runtime\NFeInvalidationInterpreter;
use sabbajohn\FiscalCore\Runtime\NFeInvalidationPreparer;
use sabbajohn\FiscalCore\Runtime\NFeInvalidationState;
use sabbajohn\FiscalCore\Runtime\NFeInvalidationXml;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\OperationTools;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;
use Tests\Support\NFeInvalidationFixture as F;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeInvalidationFixture.php';

final class NFeInvalidationTransportTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    private function material(string $issuer = '11222333000181'): PfxMaterial
    {
        $f = \TestCertificateFile::create('Inutilizacao sintetica de transporte', cnpj: $issuer);
        $this->files[] = $f['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($f['path'])), new SecretValue($f['password']));
    }

    public function test_sends_exact_prepared_bytes_for_both_models_after_guard_and_retains_raw_response(): void
    {
        $env = getenv();
        foreach ([55, 65] as $model) {
            $config = F::configuration($model);
            $m = $this->material();
            $p = (new NFeInvalidationPreparer)->prepare($config, $m, new DateTimeImmutable, F::request($model));
            $raw = "\n".F::soap(F::response($p->expected))."\n";
            $guards = 0;
            $factory = new InvalidationTestTransportFactory(function () use ($p, $raw, &$guards): SoapInterface {
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects(self::once())->method('send')->willReturnCallback(function ($url, $method, $action, $version, $parameters, $namespaces, $body) use ($p, $raw, &$guards): string {
                    self::assertSame(1, $guards);
                    self::assertStringStartsWith('https://', $url);
                    self::assertSame('nfeInutilizacaoNF', $method);
                    self::assertStringContainsString('NFeInutilizacao4', $action);
                    self::assertSame(SOAP_1_2, $version);
                    self::assertSame(['nfeDadosMsg' => $p->requestXml()], $parameters);
                    self::assertSame('<nfeDadosMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeInutilizacao4">'.$p->requestXml().'</nfeDadosMsg>', $body);

                    return $raw;
                });

                return $soap;
            });
            $o = (new NFeInvalidationClient(new NFeRuntime($factory)))->transmit($config, $m, new DateTimeImmutable, $p,
                function (string $hash) use ($p, &$guards): void {
                    self::assertSame($p->requestHash, $hash);
                    $guards++;
                });
            self::assertSame(NFeInvalidationState::Invalidated, $o->result->state);
            self::assertFalse($o->result->requiresReconciliation());
            self::assertSame('135260000000001', $o->result->protocol);
            self::assertSame($raw, $o->responseXml());
            self::assertSame(hash('sha256', $raw), $o->responseHash);
            self::assertSame(strlen($raw), $o->responseBytes);
            self::assertCount(1, $factory->directories);
            self::assertDirectoryDoesNotExist($factory->directories[0]);
            self::assertStringNotContainsString('<retInutNFe', json_encode($o));
            self::assertStringNotContainsString($p->expected->issuerDocument, print_r($o, true));
        }
        self::assertSame($env, getenv());
    }

    public function test_interprets_raw_and_both_soap_versions_without_searching_headers_or_other_services(): void
    {
        $r = F::request();
        $good = F::response($r);
        $i = new NFeInvalidationInterpreter('PL_010_V1.30');
        foreach ([$good, F::soap($good), F::soap($good, 'http://schemas.xmlsoap.org/soap/envelope/')] as $xml) {
            self::assertSame(NFeInvalidationState::Invalidated, $i->interpret($xml, $r)->state);
        }
        $header = '<s:Header>'.$good.'</s:Header>';
        $rejected = $i->interpret(F::soap(F::response($r, '241', null), header: $header), $r);
        self::assertSame(NFeInvalidationState::Rejected, $rejected->state);
        self::assertTrue($rejected->requiresReconciliation());
        foreach ([str_replace('NFeInutilizacao4', 'NFeConsultaProtocolo4', F::soap($good)),
            str_replace('</s:Body>', $good.'</s:Body>', F::soap($good)),
            str_replace('</nfeResultMsg>', $good.'</nfeResultMsg>', F::soap($good)),
            '<wrapper>'.$good.'</wrapper>', '<!DOCTYPE retInutNFe [<!ENTITY x SYSTEM "file:///etc/passwd">]>'.$good,
            '', '<html>HTTP200</html>', $good.str_repeat(' ', NFeInvalidationInterpreter::MAX_BYTES)] as $xml) {
            self::assertSame(NFeInvalidationState::Unknown, $i->interpret($xml, $r)->state);
        }
    }

    public function test_registered_result_requires_full_range_identity_and_complete_protocol(): void
    {
        $r = F::request();
        $xml = F::response($r);
        $i = new NFeInvalidationInterpreter('PL_010_V1.30');
        foreach ([['<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>'], ['<cUF>35</cUF>', '<cUF>33</cUF>'],
            ['<ano>26</ano>', '<ano>25</ano>'], ['<CNPJ>11222333000181</CNPJ>', '<CNPJ>11444777000161</CNPJ>'],
            ['<mod>55</mod>', '<mod>65</mod>'], ['<serie>1</serie>', '<serie>2</serie>'],
            ['<nNFIni>42</nNFIni>', '<nNFIni>43</nNFIni>'], ['<nNFFin>45</nNFFin>', '<nNFFin>46</nNFFin>'],
            ['<nProt>135260000000001</nProt>', ''], ['<CNPJ>11222333000181</CNPJ>', ''],
            ['<dhRecbto>2026-12-01T10:00:00-03:00</dhRecbto>', '<dhRecbto>2026-02-30T10:00:00-03:00</dhRecbto>'],
            ['<infInut>', '<infInut Id="IDother">']] as [$from, $to]) {
            self::assertSame(NFeInvalidationState::Unknown, $i->interpret(str_replace($from, $to, $xml), $r)->state);
        }
        foreach ([str_repeat('0', 15), str_repeat('1', 14), str_repeat('1', 16), str_repeat('1', 18)] as $protocol) {
            self::assertSame(NFeInvalidationState::Unknown, $i->interpret(F::response($r, protocol: $protocol), $r)->state);
        }
        $long = $i->interpret(F::response($r, protocol: '13526000000000001'), $r);
        self::assertSame(NFeInvalidationState::Invalidated, $long->state);
        self::assertSame('13526000000000001', $long->protocol);
    }

    public function test_duplicates_and_emission_status_never_invalidate_and_rejection_never_frees_range(): void
    {
        $r = F::request();
        $i = new NFeInvalidationInterpreter('PL_010_V1.30');
        foreach (['100', '101', '104', '135', '206', '256', '563', '656', '999'] as $status) {
            $result = $i->interpret(F::response($r, $status), $r);
            self::assertSame(NFeInvalidationState::Unknown, $result->state);
            self::assertTrue($result->requiresReconciliation());
            self::assertNull($result->protocol);
        }
        foreach (['201', '203', '207', '224', '241', '453', '454'] as $status) {
            $result = $i->interpret(F::response($r, $status, null), $r);
            self::assertSame(NFeInvalidationState::Rejected, $result->state);
            self::assertTrue($result->requiresReconciliation());
            self::assertNull($result->protocol);
        }
        // Rejection may omit range identity, but any supplied conflicting field invalidates its classification.
        $minimal = preg_replace('~<(ano|CNPJ|mod|serie|nNFIni|nNFFin)>[^<]+</\1>~', '', F::response($r, '203', null));
        self::assertSame(NFeInvalidationState::Rejected, $i->interpret($minimal, $r)->state);
        self::assertSame(NFeInvalidationState::Unknown, $i->interpret(str_replace('<serie>1</serie>', '<serie>2</serie>', F::response($r, '241', null)), $r)->state);
    }

    public function test_optional_response_signature_is_verified_when_present(): void
    {
        $r = F::request();
        $m = $this->material();
        $cert = $m->parse(new DateTimeImmutable);
        $xml = str_replace('<infInut>', '<infInut Id="ID135260000000001">', F::response($r));
        $signed = Signer::sign($cert, $xml, 'infInut', 'Id', OPENSSL_ALGO_SHA1, [false, false, null, null]);
        $i = new NFeInvalidationInterpreter('PL_010_V1.30');
        $result = $i->interpret($signed, $r);
        self::assertSame(NFeInvalidationState::Invalidated, $result->state);
        self::assertSame(openssl_x509_fingerprint((string) $cert->publicKey, 'sha256'), $result->signerFingerprint);
        $rejection = str_replace('<infInut>', '<infInut Id="ID135260000000001">', F::response($r, '241', null));
        $signedRejection = Signer::sign($cert, $rejection, 'infInut', 'Id', OPENSSL_ALGO_SHA1, [false, false, null, null]);
        self::assertSame(NFeInvalidationState::Rejected, $i->interpret($signedRejection, $r)->state);
        $badRejection = preg_replace('~<SignatureValue>[^<]+</SignatureValue>~', '<SignatureValue>'.base64_encode(str_repeat('x', 256)).'</SignatureValue>', $signedRejection);
        self::assertSame(NFeInvalidationState::Unknown, $i->interpret($badRejection, $r)->state);

        foreach ([str_replace('URI="#ID135260000000001"', 'URI="#other"', $signed),
            preg_replace('~<SignatureValue>[^<]+</SignatureValue>~', '<SignatureValue>'.base64_encode(str_repeat('x', 256)).'</SignatureValue>', $signed),
            str_replace('rsa-sha1', 'rsa-sha256', $signed)] as $bad) {
            self::assertSame(NFeInvalidationState::Unknown, $i->interpret($bad, $r)->state);
        }
    }

    public function test_guard_refusal_propagates_before_soap_and_transport_failure_stays_unknown_without_retry(): void
    {
        $config = F::configuration();
        $m = $this->material();
        $p = (new NFeInvalidationPreparer)->prepare($config, $m, new DateTimeImmutable, F::request());
        foreach ([true, false] as $refuse) {
            $calls = 0;
            $guards = 0;
            $factory = new InvalidationTestTransportFactory(function () use (&$calls): SoapInterface {
                $soap = $this->createMock(SoapInterface::class);
                $soap->method('send')->willReturnCallback(function () use (&$calls): never {
                    $calls++;
                    throw new \LogicException('private-provider-url-and-password');
                });

                return $soap;
            });
            $client = new NFeInvalidationClient(new NFeRuntime($factory));
            try {
                $o = $client->transmit($config, $m, new DateTimeImmutable, $p, function () use ($refuse, &$guards): void {
                    $guards++;
                    if ($refuse) {
                        throw new \DomainException('range already fenced');
                    }
                });
                self::assertFalse($refuse);
                self::assertSame(NFeInvalidationState::Unknown, $o->result->state);
                self::assertSame('invalidation_transport_outcome_unknown', $o->result->reason);
                self::assertNull($o->responseXml());
                self::assertNull($o->responseHash);
                self::assertNull($o->responseBytes);
                self::assertStringNotContainsString('private-provider', json_encode($o));
            } catch (\DomainException $e) {
                self::assertTrue($refuse);
                self::assertSame('range already fenced', $e->getMessage());
            }
            self::assertSame(1, $guards);
            self::assertSame($refuse ? 0 : 1, $calls);
            self::assertDirectoryDoesNotExist($factory->directories[0]);
        }
    }

    public function test_context_and_signer_mismatch_fail_before_factory_or_guard(): void
    {
        $config = F::configuration();
        $m = $this->material();
        $p = (new NFeInvalidationPreparer)->prepare($config, $m, new DateTimeImmutable, F::request());
        $factory = new InvalidationTestTransportFactory(static function (): SoapInterface {
            self::fail('Factory invoked for mismatched request');
        });
        $client = new NFeInvalidationClient(new NFeRuntime($factory));
        foreach ([[F::configuration(65), $m], [F::configuration(environment: 1), $m],
            [F::configuration(issuer: '11444777000161'), $m], [$config, $this->material()]] as [$otherConfig, $otherMaterial]) {
            try {
                $client->transmit($otherConfig, $otherMaterial, new DateTimeImmutable, $p, static function (): void {
                    self::fail('Guard invoked for mismatched request');
                });
                self::fail('Mismatched context/signer accepted');
            } catch (RuntimeException $e) {
                self::assertStringNotContainsString('password', $e->getMessage());
            }
        }
        self::assertSame([], $factory->directories);
    }

    public function test_one_operation_object_cannot_send_prepared_range_twice(): void
    {
        $config = F::configuration();
        $m = $this->material();
        $p = (new NFeInvalidationPreparer)->prepare($config, $m, new DateTimeImmutable, F::request());
        $guards = 0;
        $factory = new InvalidationTestTransportFactory(function () use ($p): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturn(F::response($p->expected));

            return $soap;
        });
        try {
            (new NFeRuntime($factory))->execute($config, $m, new DateTimeImmutable,
                function (OperationTools $tools) use ($p, $config, &$guards): void {
                    $guard = function () use (&$guards): void {
                        $guards++;
                    };
                    $tools->invalidatePrepared($p, $config, $guard);
                    $tools->invalidatePrepared($p, $config, $guard);
                });
            self::fail('Second send accepted');
        } catch (RuntimeException $e) {
            self::assertSame('Prepared invalidation already attempted in this operation.', $e->getMessage());
        }
        self::assertSame(1, $guards);
        self::assertDirectoryDoesNotExist($factory->directories[0]);
    }

    public function test_persistent_client_keeps_a_b_a_contexts_and_failed_response_separate(): void
    {
        $environment = getenv();
        $active = [];
        $seen = [];
        $guards = 0;
        $factory = new InvalidationTestTransportFactory(function (Certificate $certificate) use (&$active, &$seen): SoapInterface {
            self::assertSame($active['prepared']->signerFingerprint, openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256'));
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturnCallback(function ($url, $method, $action, $version, $parameters) use (&$active, &$seen): string {
                $dom = NFeInvalidationXml::load($parameters['nfeDadosMsg']);
                $seen[] = [$dom->getElementsByTagName('CNPJ')->item(0)->textContent,
                    $dom->getElementsByTagName('tpAmb')->item(0)->textContent, $dom->getElementsByTagName('mod')->item(0)->textContent];
                if ($active['fail']) {
                    throw new \LogicException('synthetic B transport failure');
                }

                return $active['response'];
            });

            return $soap;
        });
        $client = new NFeInvalidationClient(new NFeRuntime($factory));
        foreach ([['11222333000181', 2, 55, false], ['11444777000161', 1, 65, true], ['11222333000181', 2, 55, false]] as $index => [$issuer, $env, $model, $fail]) {
            $m = $this->material($issuer);
            $config = F::configuration($model, $issuer, $env);
            $p = (new NFeInvalidationPreparer)->prepare($config, $m, new DateTimeImmutable, F::request($model, $issuer, $env));
            $active = ['prepared' => $p, 'fail' => $fail, 'response' => str_repeat("\n", $index + 1).F::response($p->expected)];
            $o = $client->transmit($config, $m, new DateTimeImmutable, $p, function (string $hash) use ($p, &$guards): void {
                self::assertSame($p->requestHash, $hash);
                $guards++;
            });
            self::assertSame($fail ? NFeInvalidationState::Unknown : NFeInvalidationState::Invalidated, $o->result->state, 'iteration='.$index.' reason='.$o->result->reason);
            self::assertSame($fail ? null : $active['response'], $o->responseXml());
            self::assertSame($fail ? null : hash('sha256', $active['response']), $o->responseHash);
        }
        self::assertSame([['11222333000181', '2', '55'], ['11444777000161', '1', '65'], ['11222333000181', '2', '55']], $seen);
        self::assertSame(3, $guards);
        self::assertCount(3, array_unique($factory->directories));
        foreach ($factory->directories as $directory) {
            self::assertDirectoryDoesNotExist($directory);
        }
        self::assertSame($environment, getenv());
    }

    public function test_oversized_raw_response_retains_actual_hash_size_and_never_becomes_success(): void
    {
        $m = $this->material();
        $config = F::configuration();
        $p = (new NFeInvalidationPreparer)->prepare($config, $m, new DateTimeImmutable, F::request());
        $raw = F::response($p->expected).str_repeat(' ', NFeInvalidationInterpreter::MAX_BYTES);
        $factory = new InvalidationTestTransportFactory(function () use ($raw): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturn($raw);

            return $soap;
        });
        $guards = 0;
        $o = (new NFeInvalidationClient(new NFeRuntime($factory)))->transmit($config, $m, new DateTimeImmutable, $p,
            function () use (&$guards): void {
                $guards++;
            });
        self::assertSame(1, $guards);
        self::assertSame(NFeInvalidationState::Unknown, $o->result->state);
        self::assertTrue($o->result->requiresReconciliation());
        self::assertNull($o->responseXml());
        self::assertSame(hash('sha256', $raw), $o->responseHash);
        self::assertSame(strlen($raw), $o->responseBytes);
        self::assertDirectoryDoesNotExist($factory->directories[0]);
        $this->expectException(RuntimeException::class);
        serialize($o);
    }
}

final class InvalidationTestTransportFactory implements SoapTransportFactory
{
    public array $directories = [];

    public function __construct(public \Closure $callback) {}

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $this->directories[] = $temporaryDirectory;

        return ($this->callback)($certificate, $temporaryDirectory);
    }
}
