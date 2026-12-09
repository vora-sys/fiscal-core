<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMDocument;
use NFePHP\NFe\Tools;
use ReflectionClass;

/** Bounded standard CNPJ request boundary; no caller-selected files or schema aliases. */
final class NFeInvalidationXml
{
    public const MAX_REQUEST_BYTES = 65536;

    public static function load(#[\SensitiveParameter] string $xml): DOMDocument
    {
        return NFeEventXml::load($xml, 'inutNFe', self::MAX_REQUEST_BYTES);
    }

    public static function validate(DOMDocument $dom, string $schema): void
    {
        self::validateRoot($dom, $schema, 'inutNFe');
    }

    public static function loadResponse(#[\SensitiveParameter] string $xml): DOMDocument
    {
        return NFeEventXml::load($xml, 'retInutNFe', NFeInvalidationInterpreter::MAX_BYTES, true, 'NFeInutilizacao4');
    }

    public static function schemaPath(string $schema, string $root): string
    {
        if (! preg_match('/\APL_[0-9]+_V[0-9]+(?:\.[0-9]+)*\z/', $schema)) {
            throw new RuntimeException('Invalid explicit invalidation schema.');
        }
        if (! in_array($root, ['inutNFe', 'retInutNFe'], true)) {
            throw new RuntimeException('Invalid explicit invalidation schema root.');
        }
        $package = dirname((new ReflectionClass(Tools::class))->getFileName(), 2);
        $path = $package.'/schemes/'.$schema.'/'.$root.'_v4.00.xsd';
        if (! is_file($path)) {
            throw new RuntimeException('Requested invalidation schema is not installed.');
        }

        return $path;
    }

    public static function validateRoot(DOMDocument $dom, string $schema, string $root): void
    {
        $path = self::schemaPath($schema, $root);
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->schemaValidate($path)) {
                throw new RuntimeException('Invalidation XML schema validation failed.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
