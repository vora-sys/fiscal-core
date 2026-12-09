<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use DOMDocument;
use NFePHP\Common\Signer;
use NFePHP\Common\UFList;

/** Offline signing only: never chooses year/range, reserves numbers or calls SOAP. */
final class NFeInvalidationPreparer
{
    public function prepare(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at, NFeInvalidationRequest $request): NFePreparedInvalidation
    {
        $request->assertConfiguration($configuration);
        if ($request->year > (int) $at->format('Y')) {
            throw new RuntimeException('Invalidation year exceeds the explicit operation year.');
        }
        $dom = new DOMDocument('1.0', 'UTF-8');
        $root = $dom->createElementNS(NFeDocumentXml::NS, 'inutNFe');
        $root->setAttribute('versao', '4.00');
        $dom->appendChild($root);
        $info = $dom->createElementNS(NFeDocumentXml::NS, 'infInut');
        $info->setAttribute('Id', $request->requestId());
        $root->appendChild($info);
        $fields = ['tpAmb' => (string) $request->environment, 'xServ' => 'INUTILIZAR',
            'cUF' => (string) UFList::getCodeByUF($request->uf), 'ano' => substr((string) $request->year, -2),
            'CNPJ' => $request->issuerDocument, 'mod' => (string) $request->model, 'serie' => (string) $request->series,
            'nNFIni' => (string) $request->firstNumber, 'nNFFin' => (string) $request->lastNumber, 'xJust' => $request->justification];
        foreach ($fields as $name => $value) {
            $element = $dom->createElementNS(NFeDocumentXml::NS, $name);
            $element->appendChild($dom->createTextNode($value));
            $info->appendChild($element);
        }
        $certificate = $material->parse($at);
        try {
            $signed = Signer::sign($certificate, $dom->saveXML($root), 'infInut', 'Id', OPENSSL_ALGO_SHA1, [false, false, null, null]);
        } catch (\Throwable) {
            throw new RuntimeException('Unable to sign prepared invalidation.');
        }

        return NFePreparedInvalidation::restore($configuration, $signed, $request);
    }
}
