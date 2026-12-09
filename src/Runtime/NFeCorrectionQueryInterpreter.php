<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use DOMElement;

/** Query evidence for the exact retained signed event; never ledger/retransmission authority. */
final class NFeCorrectionQueryInterpreter
{
    public const MAX_BYTES = NFeCorrectionInterpreter::MAX_BYTES;

    public const MAX_EVENTS = 64;

    public function __construct(private readonly string $schema)
    {
        NFeEventXml::schemaPath($schema, 'retConsSitNFe');
    }

    public function interpret(#[\SensitiveParameter] string $xml, NFeCorrectionQueryRequest $query): NFeCorrectionResult
    {
        try {
            $prepared = $query->prepared;
            if ($prepared->schema !== $this->schema) {
                return $this->unknown('correction_query_schema_mismatch');
            }
            $expected = $prepared->expected;
            $dom = NFeEventXml::load($xml, 'retConsSitNFe', self::MAX_BYTES, true, 'NFeConsultaProtocolo4');
            NFeEventXml::validate($dom, $this->schema, 'retConsSitNFe');
            $root = $dom->documentElement;
            if (! $this->identity($root, $expected, 'cUF')) {
                return $this->unknown('correction_query_identity_mismatch');
            }
            $queryStatus = NFeDocumentXml::value($root, 'cStat');
            if (! in_array($queryStatus, ['100', '150', '101', '151'], true)) {
                return $this->unknown('correction_query_document_unconfirmed');
            }
            $events = NFeDocumentXml::children($root, 'procEventoNFe');
            if (count($events) > self::MAX_EVENTS) {
                return $this->unknown('correction_query_events_excessive');
            }
            $candidate = null;
            foreach ($events as $event) {
                $request = NFeDocumentXml::child($event, 'evento');
                $info = NFeDocumentXml::child($request, 'infEvento');
                $response = NFeDocumentXml::child($event, 'retEvento');
                if ($event->getAttribute('versao') !== '1.00' || $response->getAttribute('versao') !== '1.00') {
                    return $this->unknown('correction_query_event_version_unsupported');
                }
                $reply = NFeDocumentXml::child($response, 'infEvento');
                if (! $this->identity($info, $expected, 'cOrgao') || ! $this->identity($reply, $expected, 'cOrgao')
                    || NFeDocumentXml::value($info, 'tpEvento') !== NFeDocumentXml::value($reply, 'tpEvento')
                    || NFeDocumentXml::value($info, 'nSeqEvento') !== NFeDocumentXml::value($reply, 'nSeqEvento')) {
                    return $this->unknown('correction_query_event_identity_mismatch');
                }
                if (NFeDocumentXml::value($info, 'tpEvento') !== '110110') {
                    continue;
                }
                if (NFeDocumentXml::value($info, 'nSeqEvento') !== (string) $expected->sequence) {
                    continue;
                }
                if ($candidate !== null) {
                    return $this->unknown('correction_query_event_ambiguous');
                }
                // The retained object already validated schema, fields, digest and issuer signature.
                // Exclusive C14N tolerates surrounding SOAP namespaces, not changed event/signature facts.
                $own = NFeCorrectionXml::load($prepared->signedXml(), 'evento', NFeCorrectionXml::MAX_REQUEST_BYTES)->documentElement;
                $actual = $request->C14N(true, false);
                $canonical = $own->C14N(true, false);
                if (! is_string($actual) || ! is_string($canonical) || ! hash_equals($canonical, $actual)) {
                    return $this->unknown('correction_query_signed_event_mismatch');
                }
                $candidate = $reply;
            }
            if ($candidate === null) {
                return $this->unknown('correction_query_event_missing');
            }
            $status = NFeDocumentXml::value($candidate, 'cStat');
            if ($status !== '135') {
                return $this->unknown('correction_query_event_unconfirmed', $status);
            }
            $protocol = NFeDocumentXml::value($candidate, 'nProt');
            $date = NFeDocumentXml::value($candidate, 'dhRegEvento');
            if (! $this->protocol($protocol) || ! $this->date($date)
                || ($candidate->hasAttribute('Id') && $candidate->getAttribute('Id') !== 'ID'.$protocol)) {
                return $this->unknown('correction_query_registration_incomplete', $status);
            }
            // Optional authorization/legacy evidence must not contradict the selected event.
            $authorizations = NFeDocumentXml::children($root, 'protNFe');
            if (in_array($queryStatus, ['100', '150'], true) && count($authorizations) !== 1) {
                return $this->unknown('correction_query_authorization_missing', $status);
            }
            foreach ($authorizations as $authorization) {
                $a = NFeDocumentXml::child($authorization, 'infProt');
                if (! $this->identity($a, $expected) || NFeDocumentXml::value($a, 'nProt') !== $query->authorizationProtocol
                    || NFeDocumentXml::value($a, 'digVal') !== $query->document->digestValue
                    || ! in_array(NFeDocumentXml::value($a, 'cStat'), ['100', '150'], true)) {
                    return $this->unknown('correction_query_authorization_conflict', $status);
                }
            }
            foreach (NFeDocumentXml::children($root, 'retCancNFe') as $legacy) {
                $a = NFeDocumentXml::child($legacy, 'infCanc');
                if (! $this->identity($a, $expected, 'cUF') || NFeDocumentXml::value($a, 'cStat') !== $queryStatus
                    || ! in_array($queryStatus, ['101', '151'], true) || ! $this->protocol(NFeDocumentXml::value($a, 'nProt'))
                    || ! $this->date(NFeDocumentXml::value($a, 'dhRecbto'))) {
                    return $this->unknown('correction_query_legacy_conflict', $status);
                }
            }

            return new NFeCorrectionResult(NFeCorrectionState::Registered, 'correction_query_registered', null, $status, $protocol, $date);
        } catch (RuntimeException) {
            return $this->unknown('correction_query_response_invalid');
        }
    }

    public function transportFailure(): NFeCorrectionResult
    {
        return $this->unknown('correction_query_transport_outcome_unknown');
    }

    private function identity(DOMElement $info, NFeCorrectionRequest $expected, ?string $uf = null): bool
    {
        return NFeDocumentXml::value($info, 'tpAmb') === (string) $expected->environment
            && NFeDocumentXml::value($info, 'chNFe') === $expected->accessKey
            && ($uf === null || NFeDocumentXml::value($info, $uf) === substr($expected->accessKey, 0, 2));
    }

    private function protocol(string $number): bool
    {
        return preg_match('/^(?:[0-9]{15}|[0-9]{17})$/D', $number) === 1 && trim($number, '0') !== '';
    }

    private function date(string $date): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $date);

        return $parsed !== false && $parsed->format('Y-m-d\TH:i:sP') === $date;
    }

    private function unknown(string $reason, ?string $status = null): NFeCorrectionResult
    {
        return new NFeCorrectionResult(NFeCorrectionState::Unknown, $reason, null, $status);
    }
}
