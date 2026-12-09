<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use NFePHP\Common\UFList;

/** Range-only result. Neither HTTP200, duplicate status nor emission100 confirms invalidation. */
final class NFeInvalidationInterpreter
{
    public const MAX_BYTES = 1048576;

    public function __construct(private readonly string $schema)
    {
        NFeInvalidationXml::schemaPath($schema, 'retInutNFe');
    }

    public function interpret(#[\SensitiveParameter] string $xml, NFeInvalidationRequest $expected): NFeInvalidationResult
    {
        try {
            $dom = NFeInvalidationXml::loadResponse($xml);
            NFeInvalidationXml::validateRoot($dom, $this->schema, 'retInutNFe');
            $root = $dom->documentElement;
            $info = NFeDocumentXml::child($root, 'infInut');
            $status = NFeDocumentXml::value($info, 'cStat');
            if ($root->getAttribute('versao') !== '4.00'
                || NFeDocumentXml::value($info, 'tpAmb') !== (string) $expected->environment
                || NFeDocumentXml::value($info, 'cUF') !== (string) UFList::getCodeByUF($expected->uf)) {
                return $this->unknown('invalidation_response_identity_mismatch', $status);
            }
            $fields = ['ano' => substr((string) $expected->year, -2), 'CNPJ' => $expected->issuerDocument,
                'mod' => (string) $expected->model, 'serie' => (string) $expected->series,
                'nNFIni' => (string) $expected->firstNumber, 'nNFFin' => (string) $expected->lastNumber];
            foreach ($fields as $name => $value) {
                $nodes = NFeDocumentXml::children($info, $name);
                if (($status === '102' && count($nodes) !== 1) || ($nodes !== [] && $nodes[0]->textContent !== $value)) {
                    return $this->unknown('invalidation_response_identity_mismatch', $status);
                }
            }
            $signatures = NFeDocumentXml::children($root, 'Signature', NFeDocumentXml::DS);
            $fingerprint = null;
            if ($signatures !== []) {
                $id = $info->getAttribute('Id');
                if (preg_match('/\AID(?:[0-9]{15}|[0-9]{17})\z/', $id) !== 1) {
                    return $this->unknown('invalidation_response_signature_identity_invalid', $status);
                }
                $fingerprint = NFeEventSignature::verify($root, $info, $id);
            }
            if ($status !== '102') {
                // MOC7 AnnexI: range/issuer/request rejection. No outcome here frees a number.
                if (in_array($status, ['201', '203', '207', '224', '241', '453', '454'], true)) {
                    return new NFeInvalidationResult(NFeInvalidationState::Rejected, 'invalidation_request_rejected', $status);
                }

                return $this->unknown('invalidation_status_requires_reconciliation', $status);
            }
            $protocol = NFeDocumentXml::value($info, 'nProt');
            $receivedAt = NFeDocumentXml::value($info, 'dhRecbto');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $receivedAt);
            if (! preg_match('/\A(?:[0-9]{15}|[0-9]{17})\z/', $protocol) || trim($protocol, '0') === ''
                || ! $date || $date->format('Y-m-d\TH:i:sP') !== $receivedAt
                || ($info->hasAttribute('Id') && $info->getAttribute('Id') !== 'ID'.$protocol)) {
                return $this->unknown('invalidation_registration_incomplete', $status);
            }

            return new NFeInvalidationResult(NFeInvalidationState::Invalidated, 'invalidation_registered', $status,
                $protocol, $receivedAt, $fingerprint);
        } catch (RuntimeException) {
            return $this->unknown('invalidation_response_invalid');
        }
    }

    public function transportFailure(): NFeInvalidationResult
    {
        return $this->unknown('invalidation_transport_outcome_unknown');
    }

    private function unknown(string $reason, ?string $status = null): NFeInvalidationResult
    {
        return new NFeInvalidationResult(NFeInvalidationState::Unknown, $reason, $status);
    }
}
