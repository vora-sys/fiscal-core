<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Application-authorized issuer and layout for one DPS operation. */
final class NfseDpsConfiguration
{
    public function __construct(
        public readonly NfseDpsLayout $layout,
        public readonly string $issuerDocument,
        public readonly string $municipality,
        public readonly int $issuerRole = 1,
    ) {
        if (! preg_match('/\A(?:[0-9]{11}|[A-Z0-9]{12}[0-9]{2})\z/', $issuerDocument)
            || ! preg_match('/\A[1-9][0-9]{6}\z/', $municipality) || ! in_array($issuerRole, [1, 2, 3], true)) {
            throw new RuntimeException('Invalid explicit DPS issuer configuration.');
        }
    }

    public function __debugInfo(): array
    {
        return ['environment' => $this->layout->environment, 'revision' => $this->layout->revision, 'issuer_role' => $this->issuerRole];
    }
}
