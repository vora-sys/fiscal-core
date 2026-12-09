<?php

declare(strict_types=1);

namespace Tests\Support;

use NFePHP\Common\Keys;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;

final class NFeEmissionFixture
{
    public static function key(string $issuer = '11222333000181'): string
    {
        return Keys::build(35, 26, 11, $issuer, 55, 1, 42, 1, '87654321');
    }

    public static function configuration(string $issuer = '11222333000181', int $environment = 2): NFeConfiguration
    {
        return new NFeConfiguration($issuer, 'EMPRESA SINTETICA', 'SP', $environment, 55, 'PL_010_V1.30', '4.00');
    }

    public static function xml(string $issuer = '11222333000181', int $environment = 2): string
    {
        $key = self::key($issuer);

        return strtr(file_get_contents(__DIR__.'/../Fixtures/Runtime/nfe-normal-sintetica.xml'), [
            '__KEY__' => $key, '__DV__' => $key[43], '__ENV__' => (string) $environment, '__ISSUER__' => $issuer,
        ]);
    }
}
