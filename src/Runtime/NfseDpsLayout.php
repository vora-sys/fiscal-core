<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** A local SEFIN schema revision. The XML version alone does not identify the package. */
final class NfseDpsLayout
{
    private const OFFICIAL_DSIG_WITH_DTD = '49848f732663aecb618d72ad6130c5c3240f0a10f3a1a8544b7d48a6c726046f';

    private function __construct(
        public readonly string $revision,
        public readonly string $xmlVersion,
        public readonly int $environment,
        public readonly string $schemaHash,
        public readonly string $profileHash,
        public readonly ?string $eventSchemaHash,
        public readonly bool $supportsSimplesNacionalRelease4,
        private readonly string $directory,
        private readonly ?array $operationIndicators,
        private readonly array $files,
    ) {}

    /** Optional catalogues are provisioned by the application, never supplied by a fiscal payload. */
    public static function open(string $revision, ?string $catalogueDirectory = null): self
    {
        if (! preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $revision)) {
            throw new RuntimeException('Invalid SEFIN schema revision.');
        }

        $catalogue = realpath($catalogueDirectory ?? dirname(__DIR__, 2).'/resources/nfse/nacional');
        if ($catalogue === false) {
            throw new RuntimeException('Requested SEFIN schema revision is not installed.');
        }
        $contents = @file_get_contents($catalogue.'/packages.json', length: 65536);
        $profiles = is_string($contents) ? json_decode($contents, true) : null;
        $profile = $profiles[$revision] ?? null;
        if (! is_array($profile)) {
            throw new RuntimeException('Requested SEFIN schema revision is not installed.');
        }
        $package = $profile['directory'] ?? $revision;
        $directory = is_string($package) && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $package) ? realpath($catalogue.'/'.$package) : false;
        if ($directory === false || dirname($directory) !== $catalogue || ! is_dir($directory)) {
            throw new RuntimeException('Requested SEFIN schema revision is not installed.');
        }
        $version = $profile['xmlVersion'] ?? null;
        $environment = $profile['environment'] ?? null;
        $files = $profile['files'] ?? null;
        $eventFiles = $profile['eventFiles'] ?? [];
        $indicators = $profile['operationIndicators'] ?? null;
        if (! is_string($version) || ! preg_match('/\A[0-9]\.[0-9]{2}\z/', $version)
            || ! in_array($environment, [1, 2], true) || ! is_array($files) || ! is_array($eventFiles)
            || count($files) + count($eventFiles) > 30 || array_intersect_key($files, $eventFiles) !== []
            || ! isset($files['DPS_v'.$version.'.xsd'], $files['NFSe_v'.$version.'.xsd'])) {
            throw new RuntimeException('Invalid SEFIN schema manifest.');
        }
        self::assertOperationIndicators($indicators);

        $allFiles = $files + $eventFiles;
        $camposSimples = [];
        foreach ($allFiles as $name => $hash) {
            if (! is_string($name) || ! preg_match('/\A[a-zA-Z0-9_.-]+\.xsd\z/', $name)
                || ! is_string($hash) || ! preg_match('/\A[0-9a-f]{64}\z/', $hash)) {
                throw new RuntimeException('Invalid SEFIN schema manifest entry.');
            }
            $path = $directory.'/'.$name;
            $xsd = realpath($path) === $path ? @file_get_contents($path, length: 1000001) : false;
            if (! is_string($xsd) || strlen($xsd) > 1000000 || ! hash_equals($hash, hash('sha256', $xsd))) {
                throw new RuntimeException('SEFIN schema integrity verification failed.');
            }
            $camposSimples += self::assertLocalDependencies($xsd, $hash, isset($files[$name]) ? $files : $allFiles);
        }
        ksort($files, SORT_STRING);
        $schemaHash = hash('sha256', json_encode($files, JSON_THROW_ON_ERROR));
        $profileHash = hash('sha256', json_encode([$revision, $version, $environment, $schemaHash, $indicators], JSON_THROW_ON_ERROR));
        ksort($allFiles, SORT_STRING);
        $eventSchemaHash = $eventFiles === [] ? null : hash('sha256', json_encode($allFiles, JSON_THROW_ON_ERROR));

        return new self($revision, $version, $environment, $schemaHash, $profileHash, $eventSchemaHash, count($camposSimples) === 5, $directory, $indicators, $allFiles);
    }

    private static function assertOperationIndicators(mixed $indicators): void
    {
        if ($indicators === null) {
            return;
        }
        if (! is_array($indicators) || ! is_string($indicators['version'] ?? null)
            || ! preg_match('/\A[0-9]\.[0-9]{2}\.[0-9]{2}\z/', $indicators['version'])
            || ! is_string($indicators['validFrom'] ?? null) || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $indicators['validFrom'])
            || ! is_array($indicators['codes'] ?? null) || $indicators['codes'] === [] || ! array_is_list($indicators['codes'])) {
            throw new RuntimeException('Invalid SEFIN operation indicator catalogue.');
        }
        foreach ($indicators['codes'] as $code) {
            if (! is_string($code) || ! preg_match('/\A[0-9]{6}\z/', $code)) {
                throw new RuntimeException('Invalid SEFIN operation indicator catalogue entry.');
            }
        }
    }

    /** @param array<string,string> $files */
    private static function assertLocalDependencies(string $xsd, string $hash, array $files): array
    {
        if (! preg_match('//u', $xsd) || str_contains($xsd, "\0")
            || ($hash !== self::OFFICIAL_DSIG_WITH_DTD && preg_match('/<!DOCTYPE|<!ENTITY/i', $xsd))) {
            throw new RuntimeException('Invalid SEFIN schema source.');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadXML($xsd, LIBXML_NONET) || $dom->documentElement?->namespaceURI !== 'http://www.w3.org/2001/XMLSchema'
                || $dom->documentElement->localName !== 'schema') {
                throw new RuntimeException('Invalid SEFIN schema source.');
            }
            $xpath = new DOMXPath($dom);
            $locations = $xpath->query('//@schemaLocation');
            foreach ($locations ?: [] as $location) {
                if (! isset($files[$location->nodeValue])) {
                    throw new RuntimeException('SEFIN schema dependency is missing from the manifest.');
                }
            }
            if ($xpath->query('//@xml:base')->length !== 0) {
                throw new RuntimeException('Invalid SEFIN schema source.');
            }
            $xpath->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');
            $fields = [];
            foreach (['regApIBSCBSSN', 'cAtvSN', 'vReceitaBrutaSN', 'gTribSN'] as $field) {
                if ($xpath->query('//xs:element[@name="'.$field.'"]')->length > 0) {
                    $fields[$field] = true;
                }
            }
            if ($xpath->query('//xs:simpleType[@name="TSOpSimpNac"]/xs:restriction/xs:enumeration[@value="4"]')->length > 0) {
                $fields['optantePendente'] = true;
            }

            return $fields;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function operationIndicatorVersion(string $competence): ?string
    {
        $catalogue = $this->operationIndicators;

        return $catalogue !== null && $competence >= $catalogue['validFrom'] ? $catalogue['version'] : null;
    }

    public function acceptsOperationIndicator(string $competence, string $code): bool
    {
        return $this->operationIndicatorVersion($competence) === null || in_array($code, $this->operationIndicators['codes'], true);
    }

    /** Structural validation only. The environment may be absent in the outer NFS-e. */
    public function validate(DOMDocument $document): void
    {
        $root = $document->documentElement;
        if ($document->doctype !== null || ! $root instanceof DOMElement || $root->namespaceURI !== NfseDpsXml::NS
            || ! in_array($root->localName, ['DPS', 'NFSe', 'evento', 'pedRegEvento'], true) || $root->getAttribute('versao') !== $this->xmlVersion) {
            throw new RuntimeException('XML root or version does not match the SEFIN schema.');
        }
        $file = $root->localName.'_v'.$this->xmlVersion.'.xsd';
        if (! isset($this->files[$file])) {
            throw new RuntimeException('Requested SEFIN document schema is not installed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            if (! $document->schemaValidate($this->directory.'/'.$file)) {
                $error = libxml_get_last_error();
                throw new RuntimeException('SEFIN XML schema validation failed.', $error === false ? 0 : $error->code);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
