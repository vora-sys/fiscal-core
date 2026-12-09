<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMElement;
use sabbajohn\FiscalCore\Support\NfseNacionalAccessKey;

/** Projects event evidence without changing the XML or declaring a fiscal outcome. */
final class NfseEventXml
{
    public static function read(#[\SensitiveParameter] string $xml): array
    {
        $root = NfseDpsXml::load($xml)->documentElement;
        $version = $root?->getAttribute('versao');
        if (! $root instanceof DOMElement || $root->localName !== 'evento' || $root->namespaceURI !== NfseDpsXml::NS
            || ! in_array($version, ['1.01', '1.02'], true)) {
            throw new RuntimeException('Invalid national NFS-e event root or version.');
        }

        $info = NfseDpsXml::child($root, 'infEvento');
        $request = NfseDpsXml::child($info, 'pedRegEvento');
        $requested = NfseDpsXml::child($request, 'infPedReg');
        $key = NfseDpsXml::child($requested, 'chNFSe')->textContent;
        $environment = NfseDpsXml::child($requested, 'tpAmb')->textContent;
        $sequence = NfseDpsXml::child($info, 'nSeqEvento')->textContent;
        $requestId = $requested->getAttribute('Id');
        $eventId = $info->getAttribute('Id');
        if ($request->getAttribute('versao') !== $version || ! NfseNacionalAccessKey::matches($key, $version)
            || ! in_array($environment, ['1', '2'], true) || ! preg_match('/\A[0-9]{1,3}\z/', $sequence)
            || ! preg_match('/\APRE'.preg_quote($key, '/').'([0-9]{6})\z/', $requestId, $parts)
            || $eventId !== 'EVT'.$key.$parts[1].str_pad($sequence, 3, '0', STR_PAD_LEFT)) {
            throw new RuntimeException('Invalid national NFS-e event identity.');
        }
        NfseDpsXml::child($requested, 'e'.$parts[1]);

        $official = NFeDocumentXml::children($info, 'nDFSe', NfseDpsXml::NS);
        $legacy = NFeDocumentXml::children($info, 'nDFe', NfseDpsXml::NS);
        $numbers = [...$official, ...$legacy];
        if (count($numbers) !== 1 || ($version === '1.02' && $legacy !== [])
            || ! preg_match('/\A[0-9]{1,13}\z/', $numbers[0]->textContent)) {
            throw new RuntimeException('Invalid national NFS-e event document number.');
        }

        $representation = NFeDocumentXml::children($info, 'emitRepres', NfseDpsXml::NS);
        if (count($representation) > 1 || ($version === '1.01' && $representation !== [])) {
            throw new RuntimeException('Invalid national NFS-e event representation.');
        }

        return ['versao' => $version, 'id_evento' => $eventId, 'id_pedido' => $requestId, 'chave_nfse' => $key,
            'numero_documento' => $numbers[0]->textContent, 'ambiente' => $environment, 'sequencia' => $sequence,
            'tipo_evento' => $parts[1], 'representacao' => $representation === [] ? null : self::representative($representation[0]),
            'xml_sha256' => hash('sha256', $xml)];
    }

    private static function representative(DOMElement $representation): array
    {
        $cnpjs = NFeDocumentXml::children($representation, 'CNPJ', NfseDpsXml::NS);
        $cpfs = NFeDocumentXml::children($representation, 'CPF', NfseDpsXml::NS);
        $documents = [...$cnpjs, ...$cpfs];
        $kind = NfseDpsXml::child($representation, 'indRepresentacao')->textContent;
        $pattern = $cnpjs === [] ? '/\A[0-9]{11}\z/' : '/\A[0-9A-Z]{14}\z/';
        if (count($documents) !== 1 || ! preg_match($pattern, $documents[0]->textContent) || ! in_array($kind, ['1', '2', '3'], true)) {
            throw new RuntimeException('Invalid national NFS-e event representative.');
        }

        return ['tipo' => $kind, 'documento' => $documents[0]->textContent];
    }
}
