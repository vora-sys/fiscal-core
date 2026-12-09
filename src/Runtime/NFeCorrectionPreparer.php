<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use DOMDocument;
use NFePHP\Common\Signer;

/** Offline single correction event. No Tools, SOAP, implicit time, sequence or batch. */
final class NFeCorrectionPreparer
{
    public function prepare(NFeConfiguration $configuration, PfxMaterial $material, DateTimeImmutable $at, NFeCorrectionRequest $request): NFePreparedCorrection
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
            'chNFe' => $request->accessKey, 'dhEvento' => $request->occurredAt, 'tpEvento' => '110110', 'nSeqEvento' => (string) $request->sequence, 'verEvento' => '1.00'];
        foreach ($fields as $name => $value) {
            $element = $dom->createElementNS(NFeDocumentXml::NS, $name);
            $element->appendChild($dom->createTextNode($value));
            $info->appendChild($element);
        }
        $details = $dom->createElementNS(NFeDocumentXml::NS, 'detEvento');
        $details->setAttribute('versao', '1.00');
        $info->appendChild($details);
        foreach (['descEvento' => 'Carta de Correcao', 'xCorrecao' => $request->correction, 'xCondUso' => NFePreparedCorrection::USAGE_CONDITIONS] as $name => $value) {
            $element = $dom->createElementNS(NFeDocumentXml::NS, $name);
            $element->appendChild($dom->createTextNode($value));
            $details->appendChild($element);
        }
        $certificate = $material->parse($at);
        try {
            $signed = Signer::sign($certificate, $dom->saveXML($root), 'infEvento', 'Id', OPENSSL_ALGO_SHA1, [false, false, null, null]);
        } catch (\Throwable) {
            throw new RuntimeException('Unable to sign prepared correction.');
        }

        return NFePreparedCorrection::restore($configuration, $signed, $request);
    }
}
