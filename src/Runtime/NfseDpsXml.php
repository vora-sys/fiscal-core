<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMDocument;
use DOMElement;

final class NfseDpsXml
{
    public const NS = 'http://www.sped.fazenda.gov.br/nfse';

    public const MAX_BYTES = 1048576;

    /** @param array<string,mixed> $fields Official infDPS fields, in schema order, with textual leaf values. */
    public static function create(NfseDpsConfiguration $configuration, #[\SensitiveParameter] array $fields): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $root = $dom->createElementNS(self::NS, 'DPS');
        $root->setAttribute('versao', $configuration->layout->xmlVersion);
        $dom->appendChild($root);
        $info = $dom->createElementNS(self::NS, 'infDPS');
        $root->appendChild($info);
        $budget = self::MAX_BYTES;
        $nodes = 0;
        self::append($dom, $info, $fields, $budget, $nodes);
        $info->setAttribute('Id', self::id($info, $configuration));
        $configuration->layout->validate($dom);

        return $dom;
    }

    /** @param array<array-key,mixed> $fields */
    private static function append(DOMDocument $dom, DOMElement $parent, array $fields, int &$budget, int &$nodes, int $depth = 0): void
    {
        if ($depth > 24 || $fields === [] || array_is_list($fields)) {
            throw new RuntimeException('Invalid DPS field group.');
        }
        foreach ($fields as $name => $value) {
            if (! is_string($name) || ! preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,63}\z/', $name)) {
                throw new RuntimeException('Invalid DPS field name.');
            }
            $occurrences = is_array($value) && array_is_list($value) ? $value : [$value];
            if ($occurrences === []) {
                throw new RuntimeException('Omit an absent DPS field instead of sending an empty list.');
            }
            foreach ($occurrences as $occurrence) {
                $budget -= 2 * strlen($name) + 5;
                if (++$nodes > 12000 || $budget < 0) {
                    throw new RuntimeException('DPS XML exceeds the configured limit.');
                }
                $element = $dom->createElementNS(self::NS, $name);
                $parent->appendChild($element);
                if (is_array($occurrence)) {
                    self::append($dom, $element, $occurrence, $budget, $nodes, $depth + 1);
                    continue;
                }
                if (! is_string($occurrence) || ($budget -= strlen($occurrence)) < 0
                    || ! preg_match('//u', $occurrence) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $occurrence)) {
                    throw new RuntimeException('DPS leaf values must be bounded UTF-8 strings.');
                }
                $element->appendChild($dom->createTextNode($occurrence));
            }
        }
    }

    public static function load(#[\SensitiveParameter] string $xml): DOMDocument
    {
        if ($xml === '' || strlen($xml) > self::MAX_BYTES || ! preg_match('//u', $xml)
            || str_contains($xml, "\0") || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new RuntimeException('Invalid bounded NFS-e XML.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            $dom->preserveWhiteSpace = true;
            if (! $dom->loadXML($xml, LIBXML_NONET) || $dom->doctype !== null) {
                throw new RuntimeException('Invalid bounded NFS-e XML.');
            }

            return $dom;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public static function id(DOMElement $info, NfseDpsConfiguration $configuration): string
    {
        $field = match ($configuration->issuerRole) {1 => 'prest', 2 => 'toma', default => 'interm'};
        $issuer = self::child($info, $field);
        $cpf = strlen($configuration->issuerDocument) === 11;
        $series = self::child($info, 'serie')->textContent;
        $number = self::child($info, 'nDPS')->textContent;
        $competence = self::child($info, 'dCompet')->textContent;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $competence);
        if (self::child($issuer, $cpf ? 'CPF' : 'CNPJ')->textContent !== $configuration->issuerDocument
            || self::child($info, 'cLocEmi')->textContent !== $configuration->municipality
            || self::child($info, 'tpAmb')->textContent !== (string) $configuration->layout->environment
            || self::child($info, 'tpEmit')->textContent !== (string) $configuration->issuerRole
            || ! preg_match('/\A[0-9]{1,5}\z/', $series) || ! preg_match('/\A[0-9]{1,15}\z/', $number)
            || $date === false || $date->format('Y-m-d') !== $competence) {
            throw new RuntimeException('DPS fields do not match the authorized issuer, environment or identity.');
        }
        $taxes = NFeDocumentXml::children($info, 'IBSCBS', self::NS);
        $indicator = $taxes === [] ? null : (NFeDocumentXml::children($taxes[0], 'cIndOp', self::NS)[0] ?? null);
        if ($indicator !== null && ! $configuration->layout->acceptsOperationIndicator($competence, $indicator->textContent)) {
            throw new RuntimeException('DPS cIndOp is unavailable in the selected NFS-e catalogue for this competence.');
        }

        return 'DPS'.$configuration->municipality.($cpf ? '1' : '2').str_pad($configuration->issuerDocument, 14, '0', STR_PAD_LEFT)
            .str_pad($series, 5, '0', STR_PAD_LEFT).str_pad($number, 15, '0', STR_PAD_LEFT);
    }

    public static function child(DOMElement $parent, string $name, string $namespace = self::NS): DOMElement
    {
        $children = NFeDocumentXml::children($parent, $name, $namespace);
        if (count($children) !== 1) {
            throw new RuntimeException('Missing or repeated DPS field '.$name.'.');
        }

        return $children[0];
    }
}
