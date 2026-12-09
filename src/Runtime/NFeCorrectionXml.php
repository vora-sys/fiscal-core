<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMDocument;

final class NFeCorrectionXml
{
    public const MAX_REQUEST_BYTES = 65536;

    public static function load(#[\SensitiveParameter] string $xml, string $root, int $maximum, bool $soap = false): DOMDocument
    {
        return NFeEventXml::load($xml, $root, $maximum, $soap);
    }

    public static function schemaPath(string $schema, string $root): string
    {
        if (! in_array($root, ['CCe', 'envCCe', 'retEnvCCe', 'procCCeNFe'], true)) {
            throw new RuntimeException('Invalid explicit correction schema.');
        }

        return NFeEventXml::schemaPath($schema, $root);
    }

    public static function validate(DOMDocument $dom, string $schema, string $root): void
    {
        self::schemaPath($schema, $root);
        NFeEventXml::validate($dom, $schema, $root);
    }
}
