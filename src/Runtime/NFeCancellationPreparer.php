<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use DOMDocument;
use NFePHP\Common\Signer;

/** Offline single cancellation event. No Tools, SOAP, implicit time, sequence or batch. */
final class NFeCancellationPreparer
{
    public function prepare(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at, NFeCancellationRequest $request): NFePreparedCancellation
    {
        $request->assertConfiguration($configuration);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $root = $dom->createElementNS(NFeDocumentXml::NS, 'evento');
        $root->setAttribute('versao', '1.00');
        $dom->appendChild($root);
        $info = $dom->createElementNS(NFeDocumentXml::NS, 'infEvento');
        $info->setAttribute('Id', $request->eventId());
        $root->appendChild($info);
        $fields = ['cOrgao' => substr($request->accessKey, 0, 2), 'tpAmb' => (string) $request->environment,
            strlen($configuration->document) === 11 ? 'CPF' : 'CNPJ' => $configuration->document,
            'chNFe' => $request->accessKey, 'dhEvento' => $request->occurredAt, 'tpEvento' => '110111', 'nSeqEvento' => '1', 'verEvento' => '1.00'];
        foreach ($fields as $name => $value) {
            $element = $dom->createElementNS(NFeDocumentXml::NS, $name);
            $element->appendChild($dom->createTextNode($value));
            $info->appendChild($element);
        }
        $details = $dom->createElementNS(NFeDocumentXml::NS, 'detEvento');
        $details->setAttribute('versao', '1.00');
        $info->appendChild($details);
        foreach (['descEvento' => 'Cancelamento', 'nProt' => $request->authorizationProtocol, 'xJust' => $request->justification] as $name => $value) {
            $element = $dom->createElementNS(NFeDocumentXml::NS, $name);
            $element->appendChild($dom->createTextNode($value));
            $details->appendChild($element);
        }
        $certificate = $material->parse($at);
        try {
            $signed = Signer::sign($certificate, $dom->saveXML($root), 'infEvento', 'Id', OPENSSL_ALGO_SHA1, [false, false, null, null]);
        } catch (\Throwable) {
            throw new RuntimeException('Unable to sign prepared cancellation.');
        }

        return NFePreparedCancellation::restore($configuration, $signed, $request);
    }
}
