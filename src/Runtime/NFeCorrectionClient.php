<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** Single prepared correction; current caller guard is mandatory immediately before SOAP. */
final class NFeCorrectionClient
{
    public function __construct(private readonly NFeRuntime $runtime) {}

    public function transmit(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at,
        NFePreparedCorrection $prepared, callable $beforeSend): NFeCorrectionObservation
    {
        $prepared->assertConfiguration($configuration);
        $certificate = $material->parse($at);
        $fingerprint = openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256');
        unset($certificate);
        if (! is_string($fingerprint) || ! hash_equals($prepared->signerFingerprint, $fingerprint)) {
            throw new RuntimeException('Prepared correction signer does not match material.');
        }
        $interpreter = new NFeCorrectionInterpreter($configuration->schema);

        return $this->runtime->execute($configuration, $material, $at,
            static function (OperationTools $tools) use ($prepared, $beforeSend, $interpreter): NFeCorrectionObservation {
                $effectStarted = false;
                try {
                    $response = $tools->correctPrepared($prepared, static function (string $hash) use ($beforeSend, &$effectStarted): void {
                        $beforeSend($hash);
                        $effectStarted = true;
                    });
                } catch (\Throwable $error) {
                    if (! $effectStarted) {
                        throw $error;
                    }

                    return new NFeCorrectionObservation($interpreter->transportFailure(), null);
                }

                return new NFeCorrectionObservation($interpreter->interpret($response, $prepared->expected), $response);
            });
    }
}
