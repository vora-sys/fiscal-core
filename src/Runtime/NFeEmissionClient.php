<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** Prepared single-document emission. Caller guard is mandatory at the exact SOAP boundary. */
final class NFeEmissionClient
{
    public function __construct(private readonly NFeRuntime $runtime) {}

    public function transmit(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at,
        NFePreparedEmission $prepared, callable $beforeSend): NFeSubmissionResult
    {
        $prepared->assertConfiguration($configuration);
        $certificate = $material->parse($at);
        $fingerprint = openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256');
        unset($certificate);
        if (! is_string($fingerprint) || ! hash_equals($prepared->signerFingerprint, $fingerprint)) {
            throw new RuntimeException('Prepared NFe signer does not match material.');
        }
        $interpreter = new NFeResponseInterpreter($configuration->schema);

        return $this->runtime->execute($configuration, $material, $at,
            static function (OperationTools $tools) use ($prepared, $beforeSend, $interpreter): NFeSubmissionResult {
                $effectStarted = false;
                try {
                    $response = $tools->submitPrepared($prepared, static function () use ($beforeSend, $prepared, &$effectStarted): void {
                        // OperationTools compared these exact batch bytes before this boundary.
                        $beforeSend($prepared->requestHash);
                        $effectStarted = true;
                    });
                } catch (\Throwable $error) {
                    if (! $effectStarted) {
                        // No SOAP call: preserve caller's authorization/marker failure semantics.
                        throw $error;
                    }

                    return new NFeSubmissionResult($interpreter->transportFailure(), null);
                }

                return new NFeSubmissionResult($interpreter->submission($response, $prepared->expected), $response);
            });
    }
}
