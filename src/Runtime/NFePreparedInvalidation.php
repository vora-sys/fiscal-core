<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use NFePHP\Common\UFList;

/** Exact signed range request; restore validates schema, identity, digest and signature. */
final class NFePreparedInvalidation implements \JsonSerializable
{
    private function __construct(
        #[\SensitiveParameter] private readonly string $xml,
        public readonly NFeInvalidationRequest $expected,
        public readonly string $schema,
        private readonly string $issuerLegalName,
        public readonly string $signerFingerprint,
        public readonly string $requestHash,
    ) {}

    public static function restore(NFeConfiguration $configuration, #[\SensitiveParameter] string $signedXml, NFeInvalidationRequest $expected): self
    {
        $expected->assertConfiguration($configuration);
        if (trim($signedXml) !== $signedXml || str_contains($signedXml, '<?xml')) {
            throw new RuntimeException('Prepared invalidation must contain only exact request element bytes.');
        }
        $dom = NFeInvalidationXml::load($signedXml);
        NFeInvalidationXml::validate($dom, $configuration->schema);
        $root = $dom->documentElement;
        $info = NFeDocumentXml::child($root, 'infInut');
        if ($root->getAttribute('versao') !== '4.00' || $info->getAttribute('Id') !== $expected->requestId()) {
            throw new RuntimeException('Invalidation XML does not match expected request.');
        }
        $fields = ['tpAmb' => (string) $expected->environment, 'xServ' => 'INUTILIZAR',
            'cUF' => (string) UFList::getCodeByUF($expected->uf), 'ano' => substr((string) $expected->year, -2),
            'CNPJ' => $expected->issuerDocument, 'mod' => (string) $expected->model, 'serie' => (string) $expected->series,
            'nNFIni' => (string) $expected->firstNumber, 'nNFFin' => (string) $expected->lastNumber, 'xJust' => $expected->justification];
        foreach ($fields as $name => $value) {
            if (NFeDocumentXml::value($info, $name) !== $value) {
                throw new RuntimeException('Invalidation XML does not match expected request.');
            }
        }
        $fingerprint = NFeEventSignature::verify($root, $info, $expected->requestId());

        return new self($signedXml, $expected, $configuration->schema, $configuration->legalName,
            $fingerprint, hash('sha256', $signedXml));
    }

    public function assertConfiguration(NFeConfiguration $configuration): void
    {
        $this->expected->assertConfiguration($configuration);
        if ($configuration->schema !== $this->schema || $configuration->legalName !== $this->issuerLegalName) {
            throw new RuntimeException('Prepared invalidation configuration mismatch.');
        }
    }

    public function requestXml(): string
    {
        return $this->xml;
    }

    public function jsonSerialize(): array
    {
        return ['prepared_invalidation' => true, 'schema' => $this->schema, 'request_hash' => $this->requestHash];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Prepared invalidation cannot be serialized.');
    }
}
