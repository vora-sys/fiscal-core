<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\CurlSoapTransportFactory;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\OperationTools;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;

require_once __DIR__.'/../Support/TestCertificateFile.php';

final class NFeRuntimeTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    public function test_reused_factory_keeps_configuration_certificate_and_transport_separate_in_a_b_a(): void
    {
        $a = $this->material('Empresa A', '11111111000111');
        $b = $this->material('Empresa B', '22222222000122');
        $factory = new RecordingTransportFactory;
        $runtime = new NFeRuntime($factory);
        $environment = getenv();
        $superglobals = [$_ENV, $_SERVER];
        $timezone = date_default_timezone_get();
        $results = [];

        foreach ([[$a, '11111111000111', 'SP', 2, 55], [$b, '22222222000122', 'AM', 1, 65], [$a, '11111111000111', 'SP', 2, 55]] as [$material, $document, $uf, $env, $model]) {
            $results[] = $runtime->execute($this->config($document, $uf, $env, $model), $material, new DateTimeImmutable, function (OperationTools $tools) use ($factory, $document, $uf, $env, $model) {
                self::assertSame($document, $tools->config->cnpj);
                self::assertSame($uf, $tools->config->siglaUF);
                self::assertSame($env, $tools->tpAmb);
                self::assertSame($model, $tools->model());
                self::assertSame('PL_010_V1.30', $tools->config->schemes);
                self::assertSame(0700, fileperms($factory->directories[array_key_last($factory->directories)]) & 0777);
                self::assertSame($document, $factory->documents[array_key_last($factory->documents)]);

                // NFePHP loads this operation's certificate into the transport again.
                $certificate = (new \ReflectionProperty($tools, 'certificate'))->getValue($tools);
                $signature = '';
                self::assertTrue(openssl_sign('operation-isolation', $signature, (string) $certificate->privateKey, OPENSSL_ALGO_SHA256));
                self::assertSame(1, openssl_verify('operation-isolation', $signature, (string) $certificate->publicKey, OPENSSL_ALGO_SHA256));

                return [openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256'), $signature, (string) $certificate->publicKey];
            });
        }

        self::assertSame($results[0][0], $results[2][0]);
        self::assertNotSame($results[0][0], $results[1][0]);
        self::assertSame(0, openssl_verify('operation-isolation', $results[0][1], $results[1][2], OPENSSL_ALGO_SHA256));
        self::assertCount(3, array_unique($factory->directories));
        foreach ($factory->directories as $directory) {
            self::assertDirectoryDoesNotExist($directory);
        }
        self::assertSame($environment, getenv());
        self::assertSame($superglobals, [$_ENV, $_SERVER]);
        self::assertSame($timezone, date_default_timezone_get());
    }

    public function test_failure_cleans_private_files_and_next_company_still_uses_its_own_certificate(): void
    {
        $factory = new RecordingTransportFactory;
        $runtime = new NFeRuntime($factory);
        $sentinel = tempnam(sys_get_temp_dir(), 'fiscal-outside-');
        try {
            try {
                $runtime->execute($this->config(), $this->material('A', '11111111000111'), new DateTimeImmutable, function () use ($factory, $sentinel): void {
                    $directory = $factory->directories[0];
                    mkdir($directory.'/nested', 0700);
                    file_put_contents($directory.'/nested/private.pem', 'synthetic-private-data');
                    symlink($sentinel, $directory.'/outside');
                    throw new \LogicException('transport outcome unknown');
                });
                self::fail('Failure must propagate without an automatic retry.');
            } catch (\LogicException $exception) {
                self::assertSame('transport outcome unknown', $exception->getMessage());
            }
            self::assertFileExists($sentinel);
            self::assertDirectoryDoesNotExist($factory->directories[0]);
            $runtime->execute($this->config('22222222000122'), $this->material('B', '22222222000122'), new DateTimeImmutable, function () use ($factory): void {
                self::assertSame(['11111111000111', '22222222000122'], $factory->documents);
            });
        } finally {
            unlink($sentinel);
        }
    }

    public function test_bad_material_and_future_validity_fail_before_transport_creation_without_leaking_password(): void
    {
        $factory = new RecordingTransportFactory;
        $runtime = new NFeRuntime($factory);
        foreach ([
            [new PfxMaterial(new SecretValue('invalid-pfx'), new SecretValue('do-not-leak-password')), new DateTimeImmutable],
            [$this->material('A', '11111111000111'), new DateTimeImmutable('+3 days')],
            [$this->material('A', '11111111000111'), new DateTimeImmutable('-3 days')],
        ] as [$material, $at]) {
            try {
                $runtime->execute($this->config(), $material, $at, static fn () => self::fail('Operation must not run.'));
                self::fail('Invalid certificate was accepted.');
            } catch (RuntimeException $exception) {
                self::assertNull($exception->getPrevious());
                self::assertStringNotContainsString('do-not-leak-password', $exception->getMessage());
                self::assertStringNotContainsString('invalid-pfx', $exception->getMessage());
            }
        }
        self::assertSame([], $factory->directories);
    }

    public function test_schema_must_be_installed_and_cannot_be_a_prefix_or_path(): void
    {
        foreach (['PL_010', '../PL_010_V1.30', 'PL_999_V9'] as $schema) {
            try {
                $configuration = new NFeConfiguration('11111111000111', 'Synthetic', 'SP', 2, 55, $schema, '4.00');
                (new NFeRuntime(new RecordingTransportFactory))->execute($configuration, $this->material('A', '11111111000111'), new DateTimeImmutable, static fn () => self::fail('Operation must not run.'));
                self::fail('Schema was accepted.');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_nfce_requires_explicit_secrets_and_runtime_objects_redact_and_refuse_serialization(): void
    {
        try {
            new NFeConfiguration('11111111000111', 'Synthetic', 'SP', 2, 65, 'PL_010_V1.30', '4.00');
            self::fail('Missing CSC must not have a default.');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }
        $objects = [new SecretValue('do-not-leak-secret'), $this->material('A', '11111111000111'), $this->config(model: 65)];
        foreach ($objects as $object) {
            ob_start();
            var_dump($object);
            $debug = ob_get_clean();
            self::assertStringNotContainsString('do-not-leak-secret', $debug);
            self::assertStringNotContainsString('BEGIN PRIVATE KEY', $debug);
            try {
                serialize($object);
                self::fail('Secrets must not enter queue payloads.');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
        (new NFeRuntime(new CurlSoapTransportFactory(15)))->execute($this->config(), $objects[1], new DateTimeImmutable, static function (OperationTools $tools): void {
            ob_start();
            var_dump($tools);
            self::assertStringContainsString('[REDACTED]', ob_get_clean());
            self::assertSame('{"runtime":"[REDACTED]"}', json_encode($tools, JSON_THROW_ON_ERROR));
            try {
                serialize($tools);
                self::fail('Tools serialization was accepted.');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        });
    }

    public function test_transport_bootstrap_failure_is_sanitized_and_cleaned(): void
    {
        $factory = new class implements SoapTransportFactory
        {
            public ?string $directory = null;

            public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
            {
                $this->directory = $temporaryDirectory;
                file_put_contents($temporaryDirectory.'/private.pem', 'synthetic-private-data');
                throw new \LogicException('do-not-leak-secret');
            }
        };
        try {
            (new NFeRuntime($factory))->execute($this->config(), $this->material('A', '11111111000111'), new DateTimeImmutable, static fn () => self::fail('Operation must not run.'));
            self::fail('Bootstrap failure was ignored.');
        } catch (RuntimeException $exception) {
            self::assertNull($exception->getPrevious());
            self::assertSame('Unable to initialize explicit NFe runtime.', $exception->getMessage());
        }
        self::assertDirectoryDoesNotExist($factory->directory);
    }

    public function test_two_concurrent_worker_processes_keep_their_own_certificate(): void
    {
        $workers = [];
        try {
            foreach (['11111111000111', '22222222000122'] as $document) {
                $process = proc_open([PHP_BINARY, __DIR__.'/worker.php', $document], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                fclose($pipes[0]);
                $workers[] = [$process, $pipes, $document];
            }
            $fingerprints = [];
            foreach ($workers as [$process, $pipes, $document]) {
                $output = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0, proc_close($process), $error);
                $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
                self::assertSame($document, $result['document']);
                self::assertCount(3, $result['fingerprints']);
                self::assertCount(1, array_unique($result['fingerprints']));
                $fingerprints[] = $result['fingerprints'][0];
            }
            self::assertNotSame($fingerprints[0], $fingerprints[1]);
        } finally {
            foreach ($workers as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
        }
    }

    private function material(string $name, string $document): PfxMaterial
    {
        $file = \TestCertificateFile::create($name, 'do-not-leak-secret', $document);
        $this->files[] = $file['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    }

    private function config(string $document = '11111111000111', string $uf = 'SP', int $environment = 2, int $model = 55): NFeConfiguration
    {
        return new NFeConfiguration($document, 'Synthetic', $uf, $environment, $model, 'PL_010_V1.30', '4.00',
            $model === 65 ? new SecretValue('do-not-leak-secret') : null, $model === 65 ? '000001' : null, $model === 65 ? '300' : null);
    }
}

final class RecordingTransportFactory implements SoapTransportFactory
{
    public array $directories = [];

    public array $documents = [];

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $this->directories[] = $temporaryDirectory;
        $this->documents[] = $certificate->getCnpj();

        return (new CurlSoapTransportFactory(15))->create($certificate, $temporaryDirectory);
    }
}
