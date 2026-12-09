<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapInterface;

interface SoapTransportFactory
{
    /** Must return a fresh transport. Directory is private to this operation. */
    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface;
}
