<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMDocument;
use DOMElement;

/** Validated bytes, not tenant authority. Persist via an authorized artifact boundary. */
final class NFePreparedEmission implements \JsonSerializable
{
    private const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';

    private function __construct(
        #[\SensitiveParameter] private readonly string $xml,
        private readonly string $issuerLegalName,
        public readonly NFeExpectedDocument $expected,
        public readonly string $schema,
        public readonly string $batchId,
        public readonly bool $synchronous,
        public readonly string $signerFingerprint,
        public readonly string $xmlHash,
        public readonly string $requestHash,
    ) {}

    public static function restore(NFeConfiguration $configuration, #[\SensitiveParameter] string $signedXml,
        string $expectedKey, string $batchId, bool $synchronous): self
    {
        if (! preg_match('/^[0-9]{1,15}$/D', $batchId)) {
            throw new RuntimeException('Invalid explicit NFe batch.');
        }
        if (str_contains($signedXml, '<?xml')) {
            // NFePHP strips this pattern anywhere. Reject rather than mutate signed data.
            throw new RuntimeException('Prepared NFe must contain only document element bytes.');
        }
        $dom = NFeDocumentXml::load($signedXml);
        NFeDocumentXml::identity($dom, $configuration, $expectedKey);
        NFeDocumentXml::validate($dom, $configuration->schema, 'nfe');
        $root = $dom->documentElement;
        [$digest, $fingerprint] = self::signature($root, $expectedKey);
        $expected = new NFeExpectedDocument($expectedKey, $configuration->environment, $digest);
        $expected->assertConfiguration($configuration);
        // Keep original bytes. Do not repair XML, identities or namespaces after signing.
        $xml = $signedXml;
        $request = '<enviNFe xmlns="'.NFeDocumentXml::NS.'" versao="4.00"><idLote>'.$batchId.'</idLote><indSinc>'.(int) $synchronous.'</indSinc>'.trim($xml).'</enviNFe>';
        if (strlen($request) > NFeDocumentXml::MAX_BYTES) {
            throw new RuntimeException('NFe batch exceeds byte budget.');
        }
        $batch = new DOMDocument;
        $batch->loadXML($request, LIBXML_NONET);
        NFeDocumentXml::validate($batch, $configuration->schema, 'enviNFe');

        return new self($xml, $configuration->legalName, $expected, $configuration->schema, $batchId, $synchronous,
            $fingerprint, hash('sha256', $xml), hash('sha256', $request));
    }

    /** Recheck inclusive XMLDSig in the final document context, without private key material. */
    public function assertEmbeddedSignature(DOMElement $root): void
    {
        [$digest, $fingerprint] = self::signature($root, $this->expected->accessKey);
        if (! hash_equals($this->expected->digestValue, $digest) || ! hash_equals($this->signerFingerprint, $fingerprint)) {
            throw new RuntimeException('Processed NFe signature changed.');
        }
    }

    /** @return array{string, string} */
    private static function signature(DOMElement $root, string $expectedKey): array
    {
        if ($root->localName !== 'NFe' || $root->namespaceURI !== NFeDocumentXml::NS) {
            throw new RuntimeException('Invalid signed NFe root.');
        }
        $info = NFeDocumentXml::child($root, 'infNFe');
        if ($info->getAttribute('Id') !== 'NFe'.$expectedKey) {
            throw new RuntimeException('NFe signature identity mismatch.');
        }
        $signature = NFeDocumentXml::child($root, 'Signature', NFeDocumentXml::DS);
        $signedInfo = NFeDocumentXml::child($signature, 'SignedInfo', NFeDocumentXml::DS);
        $reference = NFeDocumentXml::child($signedInfo, 'Reference', NFeDocumentXml::DS);
        $transforms = NFeDocumentXml::children(NFeDocumentXml::child($reference, 'Transforms', NFeDocumentXml::DS), 'Transform', NFeDocumentXml::DS);
        if (NFeDocumentXml::child($signedInfo, 'CanonicalizationMethod', NFeDocumentXml::DS)->getAttribute('Algorithm') !== self::C14N
            || NFeDocumentXml::child($signedInfo, 'SignatureMethod', NFeDocumentXml::DS)->getAttribute('Algorithm') !== NFeDocumentXml::DS.'rsa-sha1'
            || NFeDocumentXml::child($reference, 'DigestMethod', NFeDocumentXml::DS)->getAttribute('Algorithm') !== NFeDocumentXml::DS.'sha1'
            || $reference->getAttribute('URI') !== '#NFe'.$expectedKey || count($transforms) !== 2
            || $transforms[0]->getAttribute('Algorithm') !== NFeDocumentXml::DS.'enveloped-signature'
            || $transforms[1]->getAttribute('Algorithm') !== self::C14N) {
            throw new RuntimeException('Invalid NFe signature contract.');
        }
        $digest = NFeDocumentXml::value($reference, 'DigestValue', NFeDocumentXml::DS);
        if (! hash_equals(base64_encode(sha1($info->C14N(false, false), true)), $digest)) {
            throw new RuntimeException('NFe signature digest mismatch.');
        }
        $encodedCertificate = NFeDocumentXml::value(NFeDocumentXml::child(NFeDocumentXml::child($signature, 'KeyInfo', NFeDocumentXml::DS), 'X509Data', NFeDocumentXml::DS), 'X509Certificate', NFeDocumentXml::DS);
        $decoded = base64_decode($encodedCertificate, true);
        $signatureValue = base64_decode(NFeDocumentXml::value($signature, 'SignatureValue', NFeDocumentXml::DS), true);
        if ($decoded === false || base64_encode($decoded) !== $encodedCertificate || $signatureValue === false) {
            throw new RuntimeException('Invalid NFe signature certificate.');
        }
        $certificate = "-----BEGIN CERTIFICATE-----\n".chunk_split($encodedCertificate, 64, "\n")."-----END CERTIFICATE-----\n";
        $previous = libxml_use_internal_errors(true);
        try {
            $verified = @openssl_verify($signedInfo->C14N(false, false), $signatureValue, $certificate, OPENSSL_ALGO_SHA1);
            $fingerprint = @openssl_x509_fingerprint($certificate, 'sha256');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($verified !== 1 || ! is_string($fingerprint)) {
            throw new RuntimeException('NFe signature verification failed.');
        }

        return [$digest, $fingerprint];
    }

    public function assertConfiguration(NFeConfiguration $configuration): void
    {
        $this->expected->assertConfiguration($configuration);
        if ($configuration->schema !== $this->schema) {
            throw new RuntimeException('Prepared NFe schema does not match configuration.');
        }
        if ($configuration->legalName !== $this->issuerLegalName) {
            throw new RuntimeException('Prepared NFe issuer name does not match configuration.');
        }
    }

    public function signedXml(): string
    {
        return $this->xml;
    }

    public function jsonSerialize(): array
    {
        return ['prepared' => true, 'model' => 55, 'schema' => $this->schema, 'xml_hash' => $this->xmlHash, 'request_hash' => $this->requestHash];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Prepared NFe cannot be serialized.');
    }
}
