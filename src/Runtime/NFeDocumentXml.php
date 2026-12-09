<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use NFePHP\Common\Keys;
use NFePHP\Common\UFList;
use NFePHP\NFe\Tools;
use ReflectionClass;

/** Internal XML boundary for a single normal model55 document, never a file/URL. */
final class NFeDocumentXml
{
    public const NS = 'http://www.portalfiscal.inf.br/nfe';

    public const DS = 'http://www.w3.org/2000/09/xmldsig#';

    public const MAX_BYTES = 500000;

    public static function load(#[\SensitiveParameter] string $xml): DOMDocument
    {
        return self::parse($xml, 'NFe', self::MAX_BYTES, false);
    }

    /** Fixed processed root; response namespace prefixes do not loosen signed request loading. */
    public static function loadProcessed(#[\SensitiveParameter] string $xml): DOMDocument
    {
        return self::parse($xml, 'nfeProc', NFeResponseInterpreter::MAX_BYTES, true);
    }

    private static function parse(#[\SensitiveParameter] string $xml, string $root, int $maxBytes, bool $responsePrefixes): DOMDocument
    {
        if ($xml === '' || strlen($xml) > $maxBytes || ! preg_match('//u', $xml)
            || str_contains($xml, "\0") || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new RuntimeException('Invalid bounded NFe XML.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $dom->preserveWhiteSpace = true;
            if (! $dom->loadXML($xml, LIBXML_NONET) || $dom->doctype !== null || ! self::bounded($dom)
                || $dom->documentElement->namespaceURI !== self::NS || $dom->documentElement->localName !== $root) {
                throw new RuntimeException('Invalid bounded NFe XML.');
            }
            if (! $responsePrefixes) {
                $prefixes = (new DOMXPath($dom))->query('//namespace::*[name() != "" and name() != "xml"]');
                if ($prefixes === false || $prefixes->length !== 0) {
                    throw new RuntimeException('NFe namespace prefixes are not permitted.');
                }
            }

            return $dom;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public static function identity(DOMDocument $dom, NFeConfiguration $configuration, string $expectedKey): void
    {
        if ($configuration->model !== 55 || ! Keys::isValid($expectedKey)
            || substr($expectedKey, 0, 2) !== (string) UFList::getCodeByUF($configuration->uf)
            || substr($expectedKey, 6, 14) !== str_pad($configuration->document, 14, '0', STR_PAD_LEFT)) {
            throw new RuntimeException('Invalid prepared NFe identity.');
        }
        foreach ($dom->documentElement->childNodes as $node) {
            if ($node instanceof DOMElement && ! (($node->namespaceURI === self::NS && $node->localName === 'infNFe')
                || ($node->namespaceURI === self::DS && $node->localName === 'Signature'))) {
                throw new RuntimeException('Invalid normal NFe root structure.');
            }
        }
        $info = self::child($dom->documentElement, 'infNFe');
        $ide = self::child($info, 'ide');
        $issuer = self::child($info, 'emit');
        $documentFields = [...self::children($issuer, 'CNPJ'), ...self::children($issuer, 'CPF')];
        if (count($documentFields) !== 1 || $documentFields[0]->textContent !== $configuration->document
            || $info->getAttribute('Id') !== 'NFe'.$expectedKey || $info->getAttribute('versao') !== $configuration->xmlVersion
            || self::value($issuer, 'xNome') !== $configuration->legalName
            || self::value(self::child($issuer, 'enderEmit'), 'UF') !== $configuration->uf
            || self::value($ide, 'tpAmb') !== (string) $configuration->environment
            || self::value($ide, 'cUF') !== substr($expectedKey, 0, 2)
            || self::value($ide, 'mod') !== '55' || substr($expectedKey, 20, 2) !== '55'
            || str_pad(self::value($ide, 'serie'), 3, '0', STR_PAD_LEFT) !== substr($expectedKey, 22, 3)
            || str_pad(self::value($ide, 'nNF'), 9, '0', STR_PAD_LEFT) !== substr($expectedKey, 25, 9)
            || self::value($ide, 'tpEmis') !== '1' || $expectedKey[34] !== '1'
            || self::value($ide, 'cNF') !== substr($expectedKey, 35, 8)
            || self::value($ide, 'cDV') !== $expectedKey[43]) {
            throw new RuntimeException('NFe XML does not match expected identity.');
        }
        $date = self::value($ide, 'dhEmi');
        if (! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2})$/D', $date)
            || substr($date, 2, 2).substr($date, 5, 2) !== substr($expectedKey, 2, 4)) {
            throw new RuntimeException('NFe XML does not match expected identity.');
        }
    }

    public static function validate(DOMDocument $dom, string $schema, string $root): void
    {
        if (! preg_match('/^PL_[0-9]+_V[0-9]+(?:\.[0-9]+)*$/D', $schema) || ! in_array($root, ['nfe', 'enviNFe', 'procNFe'], true)) {
            throw new RuntimeException('Invalid explicit NFe schema.');
        }
        $package = dirname((new ReflectionClass(Tools::class))->getFileName(), 2);
        $path = $package.'/schemes/'.$schema.'/'.$root.'_v4.00.xsd';
        if (! is_file($path)) {
            throw new RuntimeException('Requested NFe schema is not installed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->schemaValidate($path)) {
                throw new RuntimeException('NFe XML schema validation failed.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<DOMElement> */
    public static function children(DOMElement $parent, string $name, string $namespace = self::NS): array
    {
        $result = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->namespaceURI === $namespace && $node->localName === $name) {
                $result[] = $node;
            }
        }

        return $result;
    }

    public static function child(DOMElement $parent, string $name, string $namespace = self::NS): DOMElement
    {
        $nodes = self::children($parent, $name, $namespace);
        if (count($nodes) !== 1) {
            throw new RuntimeException('Invalid NFe XML structure.');
        }

        return $nodes[0];
    }

    public static function value(DOMElement $parent, string $name, string $namespace = self::NS): string
    {
        $node = self::child($parent, $name, $namespace);
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                throw new RuntimeException('Invalid NFe XML scalar.');
            }
        }

        return $node->textContent;
    }

    private static function bounded(DOMNode $node, int $depth = 0, int &$count = 0): bool
    {
        if (++$count > 50000 || $depth > 32 || in_array($node->nodeType, [XML_PI_NODE, XML_ENTITY_REF_NODE, XML_COMMENT_NODE], true)) {
            return false;
        }
        foreach ($node->childNodes as $child) {
            if (! self::bounded($child, $depth + 1, $count)) {
                return false;
            }
        }

        return true;
    }
}
