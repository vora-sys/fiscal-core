<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Retain these exact signed event/batch bytes through the caller's artifact boundary. */
final class NFePreparedCancellation implements \JsonSerializable
{
    private function __construct(
        #[\SensitiveParameter] private readonly string $xml,
        #[\SensitiveParameter] private readonly string $batch,
        public readonly NFeCancellationRequest $expected,
        public readonly string $schema,
        private readonly string $issuerLegalName,
        public readonly string $signerFingerprint,
        public readonly string $xmlHash,
        public readonly string $requestHash,
    ) {}

    public static function restore(NFeConfiguration $configuration, #[\SensitiveParameter] string $signedXml, NFeCancellationRequest $expected): self
    {
        $expected->assertConfiguration($configuration);
        if (trim($signedXml) !== $signedXml || str_contains($signedXml, '<?xml')) {
            throw new RuntimeException('Prepared cancellation must contain only exact event element bytes.');
        }
        $dom = NFeCancellationXml::load($signedXml, 'evento', NFeCancellationXml::MAX_REQUEST_BYTES);
        NFeCancellationXml::validate($dom, $configuration->schema, 'eventoCancNFe');
        $root = $dom->documentElement;
        $info = NFeDocumentXml::child($root, 'infEvento');
        $details = NFeDocumentXml::child($info, 'detEvento');
        $author = strlen($configuration->document) === 11 ? 'CPF' : 'CNPJ';
        if ($root->getAttribute('versao') !== '1.00' || $info->getAttribute('Id') !== $expected->eventId()
            || NFeDocumentXml::value($info, 'cOrgao') !== substr($expected->accessKey, 0, 2)
            || NFeDocumentXml::value($info, 'tpAmb') !== (string) $expected->environment
            || NFeDocumentXml::value($info, $author) !== $configuration->document
            || NFeDocumentXml::value($info, 'chNFe') !== $expected->accessKey
            || NFeDocumentXml::value($info, 'dhEvento') !== $expected->occurredAt
            || NFeDocumentXml::value($info, 'tpEvento') !== '110111' || NFeDocumentXml::value($info, 'nSeqEvento') !== '1'
            || NFeDocumentXml::value($info, 'verEvento') !== '1.00' || $details->getAttribute('versao') !== '1.00'
            || NFeDocumentXml::value($details, 'descEvento') !== 'Cancelamento'
            || NFeDocumentXml::value($details, 'nProt') !== $expected->authorizationProtocol
            || NFeDocumentXml::value($details, 'xJust') !== $expected->justification) {
            throw new RuntimeException('Cancellation XML does not match expected request.');
        }
        $fingerprint = self::signature($root, $info, $expected->eventId());
        $batch = '<envEvento xmlns="'.NFeDocumentXml::NS.'" versao="1.00"><idLote>'.$expected->batchId.'</idLote>'.$signedXml.'</envEvento>';
        $batchDom = NFeCancellationXml::load($batch, 'envEvento', NFeCancellationXml::MAX_REQUEST_BYTES);
        NFeCancellationXml::validate($batchDom, $configuration->schema, 'envEventoCancNFe');

        return new self($signedXml, $batch, $expected, $configuration->schema, $configuration->legalName, $fingerprint,
            hash('sha256', $signedXml), hash('sha256', $batch));
    }

    private static function signature(\DOMElement $root, \DOMElement $info, string $id): string
    {
        try {
            return NFeEventSignature::verify($root, $info, $id);
        } catch (RuntimeException $e) {
            throw new RuntimeException(str_replace(['Event', 'event'], ['Cancellation', 'cancellation'], $e->getMessage()));
        }
    }

    public function assertConfiguration(NFeConfiguration $configuration): void
    {
        $this->expected->assertConfiguration($configuration);
        if ($configuration->schema !== $this->schema || $configuration->legalName !== $this->issuerLegalName) {
            throw new RuntimeException('Prepared cancellation configuration mismatch.');
        }
    }

    public function signedXml(): string
    {
        return $this->xml;
    }

    public function requestXml(): string
    {
        return $this->batch;
    }

    public function jsonSerialize(): array
    {
        return ['prepared_cancellation' => true, 'schema' => $this->schema, 'xml_hash' => $this->xmlHash, 'request_hash' => $this->requestHash];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Prepared cancellation cannot be serialized.');
    }
}
