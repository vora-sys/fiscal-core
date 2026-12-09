<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMDocument;
use NFePHP\NFe\Tools;
use ReflectionClass;

/** Internal bounded event XML boundary. Never loads a caller-supplied file or schema. */
final class NFeCancellationXml
{
    public const MAX_REQUEST_BYTES = 65536;

    public static function load(#[\SensitiveParameter] string $xml, string $rootName, int $maximum, bool $soap = false, string $service = 'NFeRecepcaoEvento4'): DOMDocument
    {
        try {
            return NFeEventXml::load($xml, $rootName, $maximum, $soap, $service);
        } catch (RuntimeException $e) {
            throw new RuntimeException(str_replace(['Event', 'event'], ['Cancellation', 'cancellation'], $e->getMessage()));
        }
    }

    public static function schemaPath(string $schema, string $root): string
    {
        if (! preg_match('/^PL_[0-9]+_V[0-9]+(?:\.[0-9]+)*$/D', $schema)
            || ! in_array($root, ['eventoCancNFe', 'envEventoCancNFe', 'retEnvEventoCancNFe', 'retConsSitNFe'], true)) {
            throw new RuntimeException('Invalid explicit cancellation schema.');
        }
        $package = dirname((new ReflectionClass(Tools::class))->getFileName(), 2);
        $version = $root === 'retConsSitNFe' ? '4.00' : '1.00';
        $path = $package.'/schemes/'.$schema.'/'.$root.'_v'.$version.'.xsd';
        if (! is_file($path)) {
            throw new RuntimeException('Requested cancellation schema is not installed.');
        }

        return $path;
    }

    public static function validate(DOMDocument $dom, string $schema, string $root): void
    {
        $path = self::schemaPath($schema, $root);
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->schemaValidate($path)) {
                throw new RuntimeException('Cancellation XML schema validation failed.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
