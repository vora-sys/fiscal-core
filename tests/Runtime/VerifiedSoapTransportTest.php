<?php

declare(strict_types=1);

namespace Tests\Runtime;

use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapCurl;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\CurlSoapTransportFactory;
use sabbajohn\FiscalCore\Runtime\NFeEmissionClient;
use sabbajohn\FiscalCore\Runtime\NFeEmissionPreparer;
use sabbajohn\FiscalCore\Runtime\NFeOperationState;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;
use Tests\Support\NFeEmissionFixture as F;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeEmissionFixture.php';

final class VerifiedSoapTransportTest extends TestCase
{
    private array $directories = [];

    private array $processes = [];

    private array $certificates = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as [$process, $pipes]) {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
        foreach ($this->certificates as $path) {
            \TestCertificateFile::cleanup($path);
        }
        foreach ($this->directories as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($directory);
        }
    }

    private function certificate(): Certificate
    {
        $f = \TestCertificateFile::create('Synthetic TLS client', cnpj: '11222333000181');
        $this->certificates[] = $f['path'];

        return Certificate::readPfx(file_get_contents($f['path']), $f['password']);
    }

    private function server(int $status = 200, string $body = "\n<response>synthetic</response>\n", ?Certificate $client = null, array $responseOptions = []): array
    {
        $directory = sys_get_temp_dir().'/fiscal-tls-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        $this->directories[] = $directory;
        if ($client !== null) {
            file_put_contents($directory.'/client-ca.pem', (string) $client->publicKey);
        }
        $config = $directory.'/openssl.cnf';
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n[server]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:localhost\n");
        $options = ['config' => $config, 'digest_alg' => 'sha256'];
        $caKey = openssl_pkey_new(['private_key_bits' => 2048]);
        $caCsr = openssl_csr_new(['commonName' => 'Private synthetic CA'], $caKey, $options);
        $ca = openssl_csr_sign($caCsr, null, $caKey, 1, $options + ['x509_extensions' => 'ca']);
        openssl_x509_export($ca, $caPem);
        file_put_contents($directory.'/ca.pem', $caPem);
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
        $cert = openssl_csr_sign($csr, $ca, $caKey, 1, $options + ['x509_extensions' => 'server']);
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents($directory.'/server.pem', $pem);
        file_put_contents($directory.'/server.key', $keyPem);
        chmod($directory.'/server.key', 0600);
        file_put_contents($directory.'/response.json', json_encode(compact('status', 'body') + $responseOptions, JSON_THROW_ON_ERROR));
        $process = proc_open([PHP_BINARY, __DIR__.'/../Support/tls-soap-server.php', $directory], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->processes[] = [$process, $pipes];
        stream_set_timeout($pipes[1], 5);
        $address = trim((string) fgets($pipes[1]));
        self::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/', $address);

        return [$directory, substr($address, strrpos($address, ':') + 1), $pipes[1]];
    }

    public function test_real_tls_accepts_explicit_trust_and_preserves_soap_body_and_response_bytes(): void
    {
        foreach ([[SOAP_1_1, 'urn:synthetic'], [SOAP_1_2, 'urn:synthetic'],
            [SOAP_1_1, '"urn:synthetic"'], [SOAP_1_2, '"urn:synthetic"']] as [$version, $action]) {
            [$directory, $port] = $this->server();
            $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
            $payload = '<signed id="synthetic"> exact bytes </signed>';
            self::assertSame("\n<response>synthetic</response>\n", $soap->send('https://localhost:'.$port, action: $action, soapver: $version, request: $payload));
            $captured = json_decode(file_get_contents($directory.'/captured.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertStringContainsString($payload, $captured['body']);
            self::assertSame($soap->requestBody, $captured['body']);
            self::assertStringContainsString($version === SOAP_1_2 ? 'application/soap+xml' : 'text/xml', $captured['head']);
            self::assertStringContainsString('"urn:synthetic"', $captured['head']);
            $keys = glob($directory.'/client/certs/*.pem');
            self::assertCount(3, $keys);
            self::assertTrue(count(array_filter($keys, static fn ($path) => str_contains(file_get_contents($path), 'ENCRYPTED PRIVATE KEY'))) > 0);
            unset($soap);
            self::assertSame([], glob($directory.'/client/certs/*.pem'));
        }
    }

    public function test_body_at_one_mib_is_preserved_exactly_for_fixed_chunked_and_close_delimited_responses(): void
    {
        $body = '<r>'.str_repeat('x', 1048576 - 7).'</r>';
        foreach ([[], ['chunked' => true], ['without_length' => true]] as $options) {
            [$directory, $port] = $this->server(body: $body, responseOptions: $options);
            $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
            self::assertSame($body, $soap->send('https://localhost:'.$port, request: '<request/>'));
            self::assertSame($body, $soap->responseBody);
        }
    }

    public function test_oversized_bodies_abort_and_never_expose_a_successful_or_partial_response(): void
    {
        $body = '<r>'.str_repeat('x', 1048576 - 6).'</r>';
        foreach ([[], ['chunked' => true], ['without_length' => true]] as $options) {
            [$directory, $port] = $this->server(body: $body, responseOptions: $options);
            $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
            try {
                $soap->send('https://localhost:'.$port, request: '<request/>');
                self::fail('Oversized HTTP body accepted.');
            } catch (RuntimeException $error) {
                self::assertSame('SOAP HTTPS exchange failed.', $error->getMessage());
                self::assertSame('', $soap->responseBody);
                self::assertSame('', $soap->responseHead);
                self::assertFileExists($directory.'/captured.json');
            }
        }
    }

    public function test_header_boundary_is_inclusive_and_preserves_exact_bytes(): void
    {
        $body = '<r/>';
        $base = "HTTP/1.1 200 Test\r\nConnection: close\r\nContent-Type: text/xml\r\nContent-Length: 4\r\n\r\n";
        $pad = 'X-Pad: '.str_repeat('x', 65536 - strlen($base) - 9)."\r\n";
        [$directory, $port] = $this->server(body: $body, responseOptions: ['extra_headers' => $pad]);
        $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
        self::assertSame($body, $soap->send('https://localhost:'.$port, request: '<request/>'));
        self::assertSame(65536, strlen($soap->responseHead));
        self::assertStringContainsString($pad, $soap->responseHead);
    }

    public function test_header_budget_includes_interim_responses_and_chunked_trailers(): void
    {
        $pad = 'X-Pad: '.str_repeat('x', 40000)."\r\n";
        foreach ([['extra_headers' => $pad.$pad],
            ['interim' => "HTTP/1.1 100 Continue\r\n".$pad."\r\n", 'extra_headers' => $pad],
            ['extra_headers' => $pad, 'chunked' => true, 'trailers' => $pad]] as $options) {
            [$directory, $port] = $this->server(responseOptions: $options);
            $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
            try {
                $soap->send('https://localhost:'.$port, request: '<request/>');
                self::fail('Oversized HTTP headers accepted.');
            } catch (RuntimeException $error) {
                self::assertSame('SOAP HTTPS exchange failed.', $error->getMessage());
                self::assertSame('', $soap->responseBody);
                self::assertSame('', $soap->responseHead);
            }
        }
    }

    public function test_wsdl_has_the_same_body_limit(): void
    {
        [$directory, $port] = $this->server(body: '<definitions>'.str_repeat('x', 1048576).'</definitions>');
        $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SOAP HTTPS exchange failed.');
        $soap->checkWsdlActive('https://localhost:'.$port);
    }

    public function test_total_timeout_does_not_add_twenty_seconds_after_connecting(): void
    {
        [$directory, $port] = $this->server(responseOptions: ['delay_microseconds' => 2300000]);
        $soap = (new CurlSoapTransportFactory(1, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
        $started = hrtime(true);
        try {
            $soap->send('https://localhost:'.$port, request: '<request/>');
            self::fail('Response after total timeout accepted.');
        } catch (RuntimeException $error) {
            self::assertSame('SOAP HTTPS exchange failed.', $error->getMessage());
            self::assertLessThan(2.2, (hrtime(true) - $started) / 1e9);
            self::assertFileExists($directory.'/captured.json');
            self::assertSame('', $soap->responseBody);
        }
    }

    public function test_real_tls_body_overflow_and_timeout_after_marker_remain_unknown_without_retry(): void
    {
        $file = \TestCertificateFile::create('Synthetic bounded emission', cnpj: '11222333000181');
        $this->certificates[] = $file['path'];
        $material = new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
        $at = new \DateTimeImmutable;
        $prepared = (new NFeEmissionPreparer)->prepare(F::configuration(), $material, $at,
            F::xml(), F::key(), '000000000000042', true);
        $authorized = '<retEnviNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>2</tpAmb>'
            .'<verAplic>SP_TEST</verAplic><cStat>104</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF><dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto>'
            .'<protNFe versao="4.00"><infProt><tpAmb>2</tpAmb><verAplic>SP_TEST</verAplic>'
            .'<chNFe>'.$prepared->expected->accessKey.'</chNFe><dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto><nProt>135260000000001</nProt>'
            .'<digVal>'.$prepared->expected->digestValue.'</digVal><cStat>100</cStat><xMotivo>Fixture sintetica</xMotivo></infProt></protNFe></retEnviNFe>';
        foreach ([['body' => '<r>'.str_repeat('x', 1048576).'</r>'],
            ['body' => '<r/>', 'delay_microseconds' => 2300000], ['body' => $authorized]] as $response) {
            [$directory, $port] = $this->server(body: $response['body'], responseOptions: $response);
            $calls = 0;
            $guards = 0;
            $operationDirectory = null;
            $transportFailure = null;
            $factory = new class implements SoapTransportFactory
            {
                public \Closure $create;

                public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
                {
                    return ($this->create)($certificate, $temporaryDirectory);
                }
            };
            $factory->create = function (Certificate $certificate, string $temporaryDirectory) use ($directory, $port, &$calls, &$guards, &$operationDirectory, &$transportFailure): SoapInterface {
                $operationDirectory = $temporaryDirectory;
                $transport = (new CurlSoapTransportFactory(1, $directory.'/ca.pem'))->create($certificate, $temporaryDirectory);
                // Route only the endpoint to loopback; the real transport receives the signed request.
                $route = $this->createMock(SoapInterface::class);
                $route->expects(self::once())->method('send')->willReturnCallback(function (...$args) use ($transport, $port, &$calls, &$guards, &$transportFailure): string {
                    self::assertSame(1, $guards);
                    $calls++;
                    $args[0] = 'https://localhost:'.$port;

                    try {
                        return $transport->send(...$args);
                    } catch (\Throwable $error) {
                        $transportFailure = $error;
                        throw $error;
                    }
                });

                return $route;
            };
            $result = (new NFeEmissionClient(new NFeRuntime($factory)))->transmit(F::configuration(), $material, $at, $prepared,
                static function (string $hash) use (&$guards, $prepared): void {
                    self::assertSame($prepared->requestHash, $hash);
                    $guards++;
                });
            if ($response['body'] === $authorized) {
                self::assertSame(NFeOperationState::Authorized, $result->result->state);
                self::assertSame($authorized, $result->responseXml());
                self::assertSame(hash('sha256', $authorized), $result->responseHash);
                self::assertSame(strlen($authorized), $result->responseBytes);
                self::assertNull($transportFailure);
            } else {
                self::assertSame(NFeOperationState::Unknown, $result->result->state);
                self::assertSame('transport_outcome_unknown', $result->result->reason);
                self::assertNull($result->responseXml());
                self::assertNull($result->responseHash);
                self::assertNull($result->responseBytes);
            }
            self::assertSame(1, $guards);
            self::assertSame(1, $calls);
            self::assertDirectoryDoesNotExist($operationDirectory);
            self::assertFileExists($directory.'/captured.json', $transportFailure === null ? 'Transport did not fail.' : get_class($transportFailure).': '.$transportFailure->getMessage());
            $captured = json_decode(file_get_contents($directory.'/captured.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertStringContainsString('<enviNFe ', $captured['body']);
            self::assertStringContainsString(F::key(), $captured['body']);
        }
    }

    public function test_real_tls_rejects_untrusted_chain_even_when_hostname_matches(): void
    {
        [$directory, $port] = $this->server();
        $soap = (new CurlSoapTransportFactory(2))->create($this->certificate(), $directory.'/client');
        try {
            $soap->send('https://localhost:'.$port, request: '<private>never-send</private>');
            self::fail('Untrusted chain accepted.');
        } catch (RuntimeException $e) {
            self::assertSame('SOAP HTTPS exchange failed.', $e->getMessage());
            self::assertFileDoesNotExist($directory.'/captured.json');
        }
        unset($soap);
        self::assertSame([], glob($directory.'/client/certs/*.pem'));
    }

    public function test_mutual_tls_sends_only_the_operation_client_certificate(): void
    {
        $a = $this->certificate();
        $b = $this->certificate();
        foreach ([$a, $b, $a] as $certificate) {
            [$directory, $port] = $this->server(client: $certificate);
            $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($certificate, $directory.'/client');
            self::assertSame("\n<response>synthetic</response>\n", $soap->send('https://localhost:'.$port, request: '<request>synthetic</request>'));
            $captured = json_decode(file_get_contents($directory.'/captured.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256'), $captured['client_fingerprint']);
        }
    }

    public function test_real_tls_rejects_wrong_hostname_even_with_trusted_chain(): void
    {
        [$directory, $port, $serverOutput] = $this->server();
        $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
        try {
            $soap->send('https://127.0.0.1:'.$port, request: '<request/>');
            self::fail('Wrong hostname accepted.');
        } catch (RuntimeException $e) {
            self::assertSame('SOAP HTTPS exchange failed.', $e->getMessage());
            self::assertSame('', stream_get_contents($serverOutput));
            self::assertTrue(feof($serverOutput));
            self::assertFileDoesNotExist($directory.'/captured.json');
        }
    }

    public function test_real_tls_proves_upstream_disable_security_false_still_accepts_untrusted_chain(): void
    {
        [$directory, $port] = $this->server();
        $soap = new SoapCurl($this->certificate());
        $soap->setTemporaryFolder($directory.'/legacy-client');
        $soap->setEncriptPrivateKey(true);
        $soap->disableSecurity(false);
        $soap->timeout(2);
        self::assertSame('<response>synthetic</response>', $soap->send('https://localhost:'.$port, request: '<synthetic/>'));
        self::assertFileExists($directory.'/captured.json');
    }

    public function test_redirects_and_http_faults_do_not_become_successful_responses(): void
    {
        foreach ([302, 500] as $status) {
            [$directory, $port] = $this->server($status, '<apparentlyValid/>');
            $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
            try {
                $soap->send('https://localhost:'.$port, request: '<request/>');
                self::fail('HTTP status accepted.');
            } catch (RuntimeException $e) {
                self::assertSame('SOAP HTTPS exchange failed.', $e->getMessage());
            }
        }
    }

    public function test_wsdl_uses_same_tls_policy(): void
    {
        [$directory, $port] = $this->server(200, '<definitions xmlns="http://schemas.xmlsoap.org/wsdl/"/>');
        $soap = (new CurlSoapTransportFactory(2, $directory.'/ca.pem'))->create($this->certificate(), $directory.'/client');
        self::assertTrue($soap->checkWsdlActive('https://localhost:'.$port));
        $captured = json_decode(file_get_contents($directory.'/captured.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('GET /?wsdl ', $captured['head']);
    }

    public function test_wsdl_rejects_untrusted_chain_before_sending_http(): void
    {
        [$directory, $port] = $this->server(200, '<definitions/>');
        $soap = (new CurlSoapTransportFactory(2))->create($this->certificate(), $directory.'/client');
        try {
            $soap->checkWsdlActive('https://localhost:'.$port);
            self::fail('Untrusted WSDL chain accepted.');
        } catch (RuntimeException $e) {
            self::assertSame('SOAP HTTPS exchange failed.', $e->getMessage());
            self::assertFileDoesNotExist($directory.'/captured.json');
        }
    }

    public function test_explicit_trust_bundle_removed_after_factory_creation_cannot_fall_back_to_system_trust(): void
    {
        [$directory] = $this->server();
        $factory = new CurlSoapTransportFactory(2, $directory.'/ca.pem');
        unlink($directory.'/ca.pem');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid SOAP trust bundle.');
        $factory->create($this->certificate(), $directory.'/client');
    }

    public function test_action_wrapper_cannot_hide_header_injection_or_nested_quotes(): void
    {
        $directory = sys_get_temp_dir().'/fiscal-tls-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        $this->directories[] = $directory;
        $soap = (new CurlSoapTransportFactory(1))->create($this->certificate(), $directory.'/client');
        foreach (["\"urn:ok\r\nX-Injected: yes\"", '"urn:bad\\value"', '""urn:bad""', '"urn:bad', 'urn:bad"'] as $action) {
            try {
                $soap->send('https://localhost:1', action: $action, request: '<request/>');
                self::fail('Invalid action accepted.');
            } catch (RuntimeException $error) {
                self::assertSame('Invalid SOAP request metadata.', $error->getMessage());
                self::assertDirectoryDoesNotExist($directory.'/client/certs');
            }
        }
    }

    public function test_insecure_policy_and_plain_http_are_rejected_before_io(): void
    {
        [$directory] = $this->server();
        $soap = (new CurlSoapTransportFactory(2))->create($this->certificate(), $directory.'/client');
        foreach ([static fn () => $soap->disableSecurity(true), static fn () => $soap->setSecurityLevel(true),
            static fn () => $soap->setEncriptPrivateKey(false),
            static fn () => $soap->send('http://localhost:1', request: '<private/>')] as $operation) {
            try {
                $operation();
                self::fail('Insecure policy accepted.');
            } catch (RuntimeException) {
                self::assertDirectoryDoesNotExist($directory.'/client/certs');
            }
        }
    }
}
