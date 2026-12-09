<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Certificate;

/** Parsing only. Tenant ownership, revocation and ICP trust belong to the caller. */
final class PfxMaterial
{
    public function __construct(
        private readonly SecretValue $contents,
        private readonly SecretValue $password,
    ) {}

    public function parse(DateTimeImmutable $at): Certificate
    {
        if (strlen($this->contents->reveal()) > 16 * 1024 * 1024 || $this->contents->reveal() === '') {
            throw new RuntimeException('Invalid PFX material.');
        }

        try {
            // No CLI fallback, process arguments, global configuration or filesystem reads.
            $certificate = @Certificate::readPfx($this->contents->reveal(), $this->password->reveal());
            $matches = @openssl_x509_check_private_key((string) $certificate->publicKey, (string) $certificate->privateKey);
        } catch (\Throwable) {
            throw new RuntimeException('Unable to parse PFX material.');
        }

        if (! $matches || $certificate->getValidFrom() > $at || $certificate->getValidTo() <= $at) {
            throw new RuntimeException('Certificate is not valid at the requested instant.');
        }

        return $certificate;
    }

    public function __debugInfo(): array
    {
        return ['material' => '[REDACTED]'];
    }

    public function __serialize(): array
    {
        throw new RuntimeException('PFX material cannot be serialized.');
    }
}
