<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMElement;

/** Signed DPS bytes plus the identity and technical evidence needed for reconciliation. */
final class NfsePreparedDps implements \JsonSerializable
{
    private const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';

    private function __construct(
        #[\SensitiveParameter] private readonly string $xml,
        public readonly string $id,
        public readonly NfseDpsLayout $layout,
        public readonly string $xmlHash,
        public readonly string $signerFingerprint,
    ) {}

    public static function restore(
        NfseDpsConfiguration $configuration,
        #[\SensitiveParameter] string $xml,
        string $expectedHash,
        string $signerFingerprint,
        string $expectedProfileHash,
    ): self
    {
        if (! hash_equals($expectedProfileHash, $configuration->layout->profileHash)) {
            throw new RuntimeException('Stored DPS was prepared with another technical profile.');
        }
        if (strlen($xml) > NfseDpsXml::MAX_BYTES || ! hash_equals($expectedHash, hash('sha256', $xml))) {
            throw new RuntimeException('Stored DPS bytes do not match the expected hash.');
        }
        $document = NfseDpsXml::load($xml);
        $root = $document->documentElement;
        if (! $root instanceof DOMElement || $root->localName !== 'DPS') {
            throw new RuntimeException('A prepared DPS requires a standalone DPS element.');
        }
        $configuration->layout->validate($document);
        $info = NfseDpsXml::child($root, 'infDPS');
        $id = NfseDpsXml::id($info, $configuration);
        if ($info->getAttribute('Id') !== $id) {
            throw new RuntimeException('DPS XML has an inconsistent identity.');
        }
        self::verifySignature($root, $info, $id, $signerFingerprint);

        return new self($xml, $id, $configuration->layout, $expectedHash, $signerFingerprint);
    }

    private static function verifySignature(DOMElement $root, DOMElement $info, string $id, string $fingerprint): void
    {
        $ds = NFeDocumentXml::DS;
        $signature = NfseDpsXml::child($root, 'Signature', $ds);
        $signedInfo = NfseDpsXml::child($signature, 'SignedInfo', $ds);
        $reference = NfseDpsXml::child($signedInfo, 'Reference', $ds);
        $transforms = NFeDocumentXml::children(NfseDpsXml::child($reference, 'Transforms', $ds), 'Transform', $ds);
        $canonical = $info->C14N(false, false);
        if ($canonical === false || NfseDpsXml::child($signedInfo, 'CanonicalizationMethod', $ds)->getAttribute('Algorithm') !== self::C14N
            || NfseDpsXml::child($signedInfo, 'SignatureMethod', $ds)->getAttribute('Algorithm') !== 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256'
            || NfseDpsXml::child($reference, 'DigestMethod', $ds)->getAttribute('Algorithm') !== 'http://www.w3.org/2001/04/xmlenc#sha256'
            || $reference->getAttribute('URI') !== '#'.$id || count($transforms) !== 2
            || $transforms[0]->getAttribute('Algorithm') !== $ds.'enveloped-signature' || $transforms[1]->getAttribute('Algorithm') !== self::C14N
            || ! hash_equals(base64_encode(hash('sha256', $canonical, true)), NfseDpsXml::child($reference, 'DigestValue', $ds)->textContent)) {
            throw new RuntimeException('DPS signature reference or digest is invalid.');
        }
        $data = NfseDpsXml::child(NfseDpsXml::child($signature, 'KeyInfo', $ds), 'X509Data', $ds);
        $encoded = NfseDpsXml::child($data, 'X509Certificate', $ds)->textContent;
        $certificate = "-----BEGIN CERTIFICATE-----\n".chunk_split($encoded, 64, "\n")."-----END CERTIFICATE-----\n";
        $observed = @openssl_x509_fingerprint($certificate, 'sha256');
        $value = base64_decode(NfseDpsXml::child($signature, 'SignatureValue', $ds)->textContent, true);
        $canonicalInfo = $signedInfo->C14N(false, false);
        if (! is_string($observed) || ! hash_equals($fingerprint, $observed) || $value === false || $value === '' || $canonicalInfo === false
            || @openssl_verify($canonicalInfo, $value, $certificate, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('DPS signature does not match the selected certificate.');
        }
    }

    public function xml(): string
    {
        return $this->xml;
    }

    public function jsonSerialize(): array
    {
        return ['revision' => $this->layout->revision, 'version' => $this->layout->xmlVersion, 'environment' => $this->layout->environment,
            'schema_hash' => $this->layout->schemaHash, 'profile_hash' => $this->layout->profileHash,
            'xml_hash' => $this->xmlHash, 'signer_fingerprint' => $this->signerFingerprint];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Prepared DPS cannot be serialized.');
    }
}
