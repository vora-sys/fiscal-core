<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** Event-only classification. No HTTP status, batch128 or duplicate response confirms cancellation. */
final class NFeCancellationInterpreter
{
    public const MAX_BYTES = 1048576;

    public function __construct(private readonly string $schema)
    {
        NFeCancellationXml::schemaPath($schema, 'retEnvEventoCancNFe');
    }

    public function interpret(#[\SensitiveParameter] string $xml, NFeCancellationRequest $expected): NFeCancellationResult
    {
        try {
            $dom = NFeCancellationXml::load($xml, 'retEnvEvento', self::MAX_BYTES, true);
            NFeCancellationXml::validate($dom, $this->schema, 'retEnvEventoCancNFe');
            $root = $dom->documentElement;
            $batch = NFeDocumentXml::value($root, 'cStat');
            if (NFeDocumentXml::value($root, 'idLote') !== $expected->batchId
                || NFeDocumentXml::value($root, 'tpAmb') !== (string) $expected->environment
                || NFeDocumentXml::value($root, 'cOrgao') !== substr($expected->accessKey, 0, 2)) {
                return $this->unknown('cancellation_batch_identity_mismatch', $batch);
            }
            if ($batch !== '128') {
                return $this->unknown('cancellation_batch_not_processed', $batch);
            }
            $events = NFeDocumentXml::children($root, 'retEvento');
            if (count($events) !== 1) {
                return $this->unknown('cancellation_event_missing_or_ambiguous', $batch);
            }
            $info = NFeDocumentXml::child($events[0], 'infEvento');
            $status = NFeDocumentXml::value($info, 'cStat');
            if (NFeDocumentXml::value($info, 'tpAmb') !== (string) $expected->environment
                || NFeDocumentXml::value($info, 'cOrgao') !== substr($expected->accessKey, 0, 2)
                || NFeDocumentXml::value($info, 'chNFe') !== $expected->accessKey
                || NFeDocumentXml::value($info, 'tpEvento') !== '110111' || NFeDocumentXml::value($info, 'nSeqEvento') !== '1') {
                return $this->unknown('cancellation_event_identity_mismatch', $batch, $status);
            }
            // A duplicate or an unlinked event requires independent evidence; never infer success.
            if (! in_array($status, ['135', '155'], true)) {
                if (in_array($status, ['222', '501', '580', '594'], true)) {
                    return new NFeCancellationResult(NFeCancellationState::Rejected, 'cancellation_request_rejected', $batch, $status);
                }

                return $this->unknown('cancellation_status_requires_reconciliation', $batch, $status);
            }
            $protocol = NFeDocumentXml::value($info, 'nProt');
            $registeredAt = NFeDocumentXml::value($info, 'dhRegEvento');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $registeredAt);
            if (! preg_match('/^(?:[0-9]{15}|[0-9]{17})$/D', $protocol) || trim($protocol, '0') === ''
                || ! $date || $date->format('Y-m-d\TH:i:sP') !== $registeredAt
                || ($info->hasAttribute('Id') && $info->getAttribute('Id') !== 'ID'.$protocol)) {
                return $this->unknown('cancellation_registration_incomplete', $batch, $status);
            }

            return new NFeCancellationResult(NFeCancellationState::Registered,
                $status === '155' ? 'cancellation_registered_late' : 'cancellation_registered', $batch, $status, $protocol, $registeredAt);
        } catch (RuntimeException) {
            return $this->unknown('cancellation_response_invalid');
        }
    }

    public function transportFailure(): NFeCancellationResult
    {
        return $this->unknown('cancellation_transport_outcome_unknown');
    }

    private function unknown(string $reason, ?string $batch = null, ?string $status = null): NFeCancellationResult
    {
        return new NFeCancellationResult(NFeCancellationState::Unknown, $reason, $batch, $status);
    }
}
