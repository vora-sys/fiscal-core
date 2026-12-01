<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Retain these exact signed event/batch bytes through the caller's artifact boundary. */
final class NFePreparedCancellation implements \JsonSerializable
{
    private const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';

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
        $ds = NFeDocumentXml::DS;
        $signature = NFeDocumentXml::child($root, 'Signature', $ds);
        $signedInfo = NFeDocumentXml::child($signature, 'SignedInfo', $ds);
        $reference = NFeDocumentXml::child($signedInfo, 'Reference', $ds);
        $transforms = NFeDocumentXml::children(NFeDocumentXml::child($reference, 'Transforms', $ds), 'Transform', $ds);
        if (NFeDocumentXml::child($signedInfo, 'CanonicalizationMethod', $ds)->getAttribute('Algorithm') !== self::C14N
            || NFeDocumentXml::child($signedInfo, 'SignatureMethod', $ds)->getAttribute('Algorithm') !== $ds.'rsa-sha1'
            || NFeDocumentXml::child($reference, 'DigestMethod', $ds)->getAttribute('Algorithm') !== $ds.'sha1'
            || $reference->getAttribute('URI') !== '#'.$id || count($transforms) !== 2
            || $transforms[0]->getAttribute('Algorithm') !== $ds.'enveloped-signature'
            || $transforms[1]->getAttribute('Algorithm') !== self::C14N) {
            throw new RuntimeException('Invalid cancellation signature contract.');
        }
        $digest = NFeDocumentXml::value($reference, 'DigestValue', $ds);
        if (! hash_equals(base64_encode(sha1($info->C14N(false, false), true)), $digest)) {
            throw new RuntimeException('Cancellation signature digest mismatch.');
        }
        $encoded = NFeDocumentXml::value(NFeDocumentXml::child(NFeDocumentXml::child($signature, 'KeyInfo', $ds), 'X509Data', $ds), 'X509Certificate', $ds);
        $decoded = base64_decode($encoded, true);
        $value = base64_decode(NFeDocumentXml::value($signature, 'SignatureValue', $ds), true);
        if ($decoded === false || base64_encode($decoded) !== $encoded || $value === false) {
            throw new RuntimeException('Invalid cancellation signature certificate.');
        }
        $certificate = "-----BEGIN CERTIFICATE-----\n".chunk_split($encoded, 64, "\n")."-----END CERTIFICATE-----\n";
        $verified = @openssl_verify($signedInfo->C14N(false, false), $value, $certificate, OPENSSL_ALGO_SHA1);
        $fingerprint = @openssl_x509_fingerprint($certificate, 'sha256');
        if ($verified !== 1 || ! is_string($fingerprint)) {
            throw new RuntimeException('Cancellation signature verification failed.');
        }

        return $fingerprint;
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
