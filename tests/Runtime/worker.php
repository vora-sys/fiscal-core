<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../Support/TestCertificateFile.php';

use sabbajohn\FiscalCore\Runtime\CurlSoapTransportFactory;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\OperationTools;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\SecretValue;

$document = $argv[1];
$file = TestCertificateFile::create('Synthetic worker', 'synthetic-worker-password', $document);
try {
    $material = new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    $configuration = new NFeConfiguration($document, 'Synthetic worker', 'SP', 2, 55, 'PL_010_V1.30', '4.00');
    $runtime = new NFeRuntime(new CurlSoapTransportFactory(15));
    $fingerprints = [];
    for ($i = 0; $i < 3; $i++) {
        $fingerprints[] = $runtime->execute($configuration, $material, new DateTimeImmutable, static function (OperationTools $tools) use ($document): string {
            $certificate = (new ReflectionProperty($tools, 'certificate'))->getValue($tools);
            if ($certificate->getCnpj() !== $document || $tools->config->cnpj !== $document) {
                throw new LogicException('Worker certificate mismatch.');
            }

            return openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256');
        });
    }
    echo json_encode(['document' => $document, 'fingerprints' => $fingerprints], JSON_THROW_ON_ERROR);
} finally {
    TestCertificateFile::cleanup($file['path']);
}
