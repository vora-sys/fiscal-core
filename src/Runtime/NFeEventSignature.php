<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Verifies XMLDSig bytes only; never grants tenant authority or event registration. */
final class NFeEventSignature
{
    private const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';

    public static function verify(\DOMElement $root, \DOMElement $info, string $id): string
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
            throw new RuntimeException('Invalid event signature contract.');
        }
        $digest = NFeDocumentXml::value($reference, 'DigestValue', $ds);
        if (! hash_equals(base64_encode(sha1($info->C14N(false, false), true)), $digest)) {
            throw new RuntimeException('Event signature digest mismatch.');
        }
        $encoded = NFeDocumentXml::value(NFeDocumentXml::child(NFeDocumentXml::child($signature, 'KeyInfo', $ds), 'X509Data', $ds), 'X509Certificate', $ds);
        $decoded = base64_decode($encoded, true);
        $value = base64_decode(NFeDocumentXml::value($signature, 'SignatureValue', $ds), true);
        if ($decoded === false || base64_encode($decoded) !== $encoded || $value === false) {
            throw new RuntimeException('Invalid event signature certificate.');
        }
        $certificate = "-----BEGIN CERTIFICATE-----\n".chunk_split($encoded, 64, "\n")."-----END CERTIFICATE-----\n";
        $verified = @openssl_verify($signedInfo->C14N(false, false), $value, $certificate, OPENSSL_ALGO_SHA1);
        $fingerprint = @openssl_x509_fingerprint($certificate, 'sha256');
        if ($verified !== 1 || ! is_string($fingerprint)) {
            throw new RuntimeException('Event signature verification failed.');
        }

        return $fingerprint;
    }
}
