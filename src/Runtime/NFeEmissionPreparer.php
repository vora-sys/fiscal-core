<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Signer;

/** Offline preparation. No Tools, SOAP, globals, legacy DTOs or inferred identities. */
final class NFeEmissionPreparer
{
    public function prepare(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at,
        #[\SensitiveParameter] string $unsignedXml, string $expectedKey, string $batchId, bool $synchronous): NFePreparedEmission
    {
        $dom = NFeDocumentXml::load($unsignedXml);
        NFeDocumentXml::identity($dom, $configuration, $expectedKey);
        if ($dom->getElementsByTagNameNS(NFeDocumentXml::DS, 'Signature')->length !== 0) {
            throw new RuntimeException('Unsigned NFe already contains a signature.');
        }
        $certificate = $material->parse($at);
        try {
            // Inclusive C14N matches the declared XMLDSIG algorithm, not a mutable library default.
            $signed = Signer::sign($certificate, $dom->saveXML($dom->documentElement), 'infNFe', 'Id', OPENSSL_ALGO_SHA1, [false, false, null, null]);
        } catch (\Throwable) {
            throw new RuntimeException('Unable to sign prepared NFe.');
        }

        return NFePreparedEmission::restore($configuration, $signed, $expectedKey, $batchId, $synchronous);
    }
}
