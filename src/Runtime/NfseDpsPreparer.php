<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Signer;

/** Creates and signs DPS XML locally. The application provisions the selected certificate. */
final class NfseDpsPreparer
{
    /** @param array<string,mixed> $fields */
    public function preview(NfseDpsConfiguration $configuration, #[\SensitiveParameter] array $fields): string
    {
        $document = NfseDpsXml::create($configuration, $fields);
        $xml = $document->saveXML($document->documentElement);
        if (! is_string($xml) || strlen($xml) > NfseDpsXml::MAX_BYTES) {
            throw new RuntimeException('DPS XML exceeds the configured limit.');
        }

        return $xml;
    }

    /** @param array<string,mixed> $fields */
    public function prepare(NfseDpsConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at, #[\SensitiveParameter] array $fields): NfsePreparedDps
    {
        $xml = $this->preview($configuration, $fields);
        $certificate = $material->parse($at);
        $fingerprint = openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256');
        if (! is_string($fingerprint)) {
            throw new RuntimeException('Unable to identify the selected DPS certificate.');
        }
        try {
            $signed = Signer::sign($certificate, $xml, 'infDPS', 'Id', OPENSSL_ALGO_SHA256, [false, false, null, null]);
        } catch (\Throwable) {
            throw new RuntimeException('Unable to sign DPS XML.');
        }

        return NfsePreparedDps::restore($configuration, $signed, hash('sha256', $signed), $fingerprint, $configuration->layout->profileHash);
    }
}
