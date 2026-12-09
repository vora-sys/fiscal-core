<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** Single prepared cancellation; current caller guard is mandatory immediately before SOAP. */
final class NFeCancellationClient
{
    public function __construct(private readonly NFeRuntime $runtime) {}

    public function transmit(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at,
        NFePreparedCancellation $prepared, callable $beforeSend): NFeCancellationObservation
    {
        $prepared->assertConfiguration($configuration);
        $certificate = $material->parse($at);
        $fingerprint = openssl_x509_fingerprint((string) $certificate->publicKey, 'sha256');
        unset($certificate);
        if (! is_string($fingerprint) || ! hash_equals($prepared->signerFingerprint, $fingerprint)) {
            throw new RuntimeException('Prepared cancellation signer does not match material.');
        }
        $interpreter = new NFeCancellationInterpreter($configuration->schema);

        return $this->runtime->execute($configuration, $material, $at,
            static function (OperationTools $tools) use ($prepared, $beforeSend, $interpreter): NFeCancellationObservation {
                $effectStarted = false;
                try {
                    $response = $tools->cancelPrepared($prepared, static function (string $hash) use ($beforeSend, &$effectStarted): void {
                        $beforeSend($hash);
                        $effectStarted = true;
                    });
                } catch (\Throwable $error) {
                    if (! $effectStarted) {
                        throw $error;
                    }

                    return new NFeCancellationObservation($interpreter->transportFailure(), null);
                }

                return new NFeCancellationObservation($interpreter->interpret($response, $prepared->expected), $response);
            });
    }
}
