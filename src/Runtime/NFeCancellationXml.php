<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use NFePHP\NFe\Tools;
use ReflectionClass;

/** Internal bounded event XML boundary. Never loads a caller-supplied file or schema. */
final class NFeCancellationXml
{
    public const MAX_REQUEST_BYTES = 65536;

    public static function load(#[\SensitiveParameter] string $xml, string $rootName, int $maximum, bool $soap = false, string $service = 'NFeRecepcaoEvento4'): DOMDocument
    {
        if (! in_array($service, ['NFeRecepcaoEvento4', 'NFeConsultaProtocolo4'], true)) {
            throw new RuntimeException('Invalid cancellation SOAP service.');
        }
        if ($xml === '' || strlen($xml) > $maximum || ! preg_match('//u', $xml)
            || str_contains($xml, "\0") || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new RuntimeException('Invalid bounded cancellation XML.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $dom->preserveWhiteSpace = true;
            if (! $dom->loadXML($xml, LIBXML_NONET) || $dom->doctype !== null || ! self::bounded($dom)) {
                throw new RuntimeException('Invalid bounded cancellation XML.');
            }
            $root = $dom->documentElement;
            if ($soap && $root->localName === 'Envelope') {
                $root = self::soapPayload($root, $service);
                $payload = new DOMDocument('1.0', 'UTF-8');
                // importNode may rewrite XMLDSig namespace prefixes, changing signed bytes.
                // Reparse only the already bounded/DTD-free selected payload instead.
                $selected = $root->C14N(false, false);
                if (! is_string($selected) || ! $payload->loadXML($selected, LIBXML_NONET)) {
                    throw new RuntimeException('Invalid cancellation SOAP payload.');
                }
                $dom = $payload;
                $root = $dom->documentElement;
            }
            if ($root->namespaceURI !== NFeDocumentXml::NS || $root->localName !== $rootName) {
                throw new RuntimeException('Invalid cancellation XML root.');
            }
            if (! $soap) {
                $prefixes = (new DOMXPath($dom))->query('//namespace::*[name() != "" and name() != "xml"]');
                if ($prefixes === false || $prefixes->length !== 0) {
                    throw new RuntimeException('Cancellation namespace prefixes are not permitted.');
                }
            }

            return $dom;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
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

    private static function soapPayload(DOMElement $envelope, string $service): DOMElement
    {
        $ns = $envelope->namespaceURI;
        if (! in_array($ns, ['http://www.w3.org/2003/05/soap-envelope', 'http://schemas.xmlsoap.org/soap/envelope/'], true)) {
            throw new RuntimeException('Invalid cancellation SOAP envelope.');
        }
        $body = null;
        $header = false;
        foreach (self::elements($envelope) as $node) {
            if ($node->namespaceURI !== $ns) {
                throw new RuntimeException('Invalid cancellation SOAP structure.');
            }
            if ($node->localName === 'Header' && ! $header && $body === null) {
                $header = true;
            } elseif ($node->localName === 'Body' && $body === null) {
                $body = $node;
            } else {
                throw new RuntimeException('Invalid cancellation SOAP structure.');
            }
        }
        $nodes = $body === null ? [] : self::elements($body);
        if (count($nodes) !== 1 || $nodes[0]->localName !== 'nfeResultMsg'
            || $nodes[0]->namespaceURI !== NFeDocumentXml::NS.'/wsdl/'.$service) {
            throw new RuntimeException('Invalid cancellation SOAP result.');
        }
        $payload = self::elements($nodes[0]);
        if (count($payload) !== 1) {
            throw new RuntimeException('Ambiguous cancellation SOAP payload.');
        }

        return $payload[0];
    }

    /** @return list<DOMElement> */
    private static function elements(DOMElement $parent): array
    {
        return array_values(array_filter(iterator_to_array($parent->childNodes), static fn ($n) => $n instanceof DOMElement));
    }

    private static function bounded(DOMNode $node, int $depth = 0, int &$count = 0): bool
    {
        if (++$count > 8192 || $depth > 32 || in_array($node->nodeType, [XML_PI_NODE, XML_ENTITY_REF_NODE, XML_COMMENT_NODE], true)) {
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
