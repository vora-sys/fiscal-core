<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** Mandatory caller guard immediately before one exact prepared request; no automatic retries. */
final class NFeInvalidationClient
{
    public function __construct(private readonly NFeRuntime $runtime) {}

    public function transmit(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at,
        NFePreparedInvalidation $prepared, callable $beforeSend): NFeInvalidationObservation
    {
        $prepared->assertConfiguration($configuration);
        if ($prepared->expected->year > (int) $at->format('Y')) {
            throw new RuntimeException('Invalidation year exceeds the explicit operation year.');
        }
        $certificate = $material->parse($at);
        $fingerprint = openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256');
        unset($certificate);
        if (! is_string($fingerprint) || ! hash_equals($prepared->signerFingerprint, $fingerprint)) {
            throw new RuntimeException('Prepared invalidation signer does not match material.');
        }
        $interpreter = new NFeInvalidationInterpreter($configuration->schema);

        return $this->runtime->execute($configuration, $material, $at,
            static function (OperationTools $tools) use ($prepared, $configuration, $beforeSend, $interpreter): NFeInvalidationObservation {
                $effectStarted = false;
                try {
                    $response = $tools->invalidatePrepared($prepared, $configuration, static function (string $hash) use ($beforeSend, &$effectStarted): void {
                        $beforeSend($hash);
                        $effectStarted = true;
                    });
                } catch (\Throwable $error) {
                    if (! $effectStarted) {
                        throw $error;
                    }

                    return new NFeInvalidationObservation($interpreter->transportFailure(), null);
                }

                return new NFeInvalidationObservation($interpreter->interpret($response, $prepared->expected), $response);
            });
    }
}
