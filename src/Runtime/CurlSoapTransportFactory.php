<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapInterface;

final class CurlSoapTransportFactory implements SoapTransportFactory
{
    public function __construct(private readonly int $timeoutSeconds, private readonly ?string $trustedCaBundle = null)
    {
        if ($timeoutSeconds < 1 || $timeoutSeconds > 120) {
            throw new RuntimeException('Invalid SOAP timeout.');
        }
        if ($trustedCaBundle !== null && (! is_file($trustedCaBundle) || ! is_readable($trustedCaBundle))) {
            throw new RuntimeException('Invalid SOAP trust bundle.');
        }
    }

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $soap = new VerifiedSoapTransport($certificate);
        $soap->setTemporaryFolder($temporaryDirectory);
        $soap->setEncriptPrivateKey(true);
        $soap->setDebugMode(false);
        $soap->disableSecurity(false);
        $soap->timeout($this->timeoutSeconds);
        if ($this->trustedCaBundle !== null) {
            $soap->loadCA($this->trustedCaBundle);
        }

        return $soap;
    }
}
