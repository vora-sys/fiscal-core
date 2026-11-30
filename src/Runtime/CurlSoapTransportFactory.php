<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapCurl;
use NFePHP\Common\Soap\SoapInterface;

final class CurlSoapTransportFactory implements SoapTransportFactory
{
    public function __construct(private readonly int $timeoutSeconds)
    {
        if ($timeoutSeconds < 1 || $timeoutSeconds > 120) {
            throw new RuntimeException('Invalid SOAP timeout.');
        }
    }

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $soap = new SoapCurl($certificate);
        $soap->setTemporaryFolder($temporaryDirectory);
        $soap->setEncriptPrivateKey(true);
        $soap->setDebugMode(false);
        $soap->disableSecurity(false);
        $soap->timeout($this->timeoutSeconds);

        return $soap;
    }
}
