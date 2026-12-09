<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMDocument;
use DOMElement;
use DOMNode;
use NFePHP\NFe\Tools;
use ReflectionClass;

/** One XML parse, exact root/namespace/direct paths; legacy recursive readers are not used. */
final class NFeResponseInterpreter
{
    public const MAX_BYTES = 1048576;

    private const NS = 'http://www.portalfiscal.inf.br/nfe';

    // Deliberately explicit, operation-specific classifications. Unmapped codes remain unknown.
    // Duplicate-key responses are NOT evidence that the expected document was rejected.
    private const RECONCILE_STATUSES = ['204', '205', '206', '218', '539', '635', '999'];

    private readonly string $schemaDirectory;

    public function __construct(string $schema)
    {
        if (! preg_match('/^PL_[0-9]+_V[0-9]+(?:\.[0-9]+)*$/D', $schema)) {
            throw new RuntimeException('Invalid response schema.');
        }
        $package = dirname((new ReflectionClass(Tools::class))->getFileName(), 2);
        $this->schemaDirectory = $package.'/schemes/'.$schema;
        foreach (['retEnviNFe', 'retConsReciNFe', 'retConsSitNFe'] as $root) {
            if (! is_file($this->schemaDirectory.'/'.$root.'_v4.00.xsd')) {
                throw new RuntimeException('Requested response schema is not installed.');
            }
        }
    }

    public function submission(string $xml, NFeExpectedDocument $expected): NFeOperationResult
    {
        return $this->interpret($xml, $expected, null);
    }

    public function receipt(string $xml, NFeExpectedDocument $expected, string $receipt): NFeOperationResult
    {
        if (! preg_match('/^[0-9]{15}$/D', $receipt)) {
            throw new RuntimeException('Invalid expected receipt.');
        }

        return $this->interpret($xml, $expected, $receipt);
    }

    /** Query absence/rejection/cancellation is never an emission rejection or permission to resend. */
    public function key(string $xml, NFeExpectedDocument $expected): NFeOperationResult
    {
        $root = $this->load($xml, 'retConsSitNFe');
        if ($root === null) {
            return $this->unknown('response_invalid');
        }
        if ($this->value($root, 'tpAmb') !== (string) $expected->environment) {
            return $this->unknown('response_environment_mismatch');
        }
        if ($this->value($root, 'chNFe') !== $expected->accessKey) {
            return $this->unknown('response_key_mismatch');
        }
        if ($this->value($root, 'cUF') !== substr($expected->accessKey, 0, 2)) {
            return $this->unknown('response_uf_mismatch');
        }
        $status = $this->value($root, 'cStat');
        // Event/cancellation projection requires its own operation-specific contract.
        if (! in_array($status, ['100', '150', '110'], true)) {
            return $this->unknown('query_state_requires_reconciliation', $status);
        }
        $protocols = $this->children($root, 'protNFe');
        if (count($protocols) !== 1 || $this->children($root, 'procEventoNFe') !== []
            || $this->children($root, 'retCancNFe') !== []) {
            return $this->unknown('query_protocol_missing_or_ambiguous', $status);
        }
        $info = $this->children($protocols[0], 'infProt')[0];
        if ($this->value($info, 'chNFe') !== $expected->accessKey) {
            return $this->unknown('protocol_key_mismatch', $status);
        }
        if ($this->value($info, 'tpAmb') !== (string) $expected->environment) {
            return $this->unknown('protocol_environment_mismatch', $status);
        }
        $documentStatus = $this->value($info, 'cStat');
        if ($documentStatus !== $status) {
            return $this->unknown('query_protocol_status_mismatch', $status, $documentStatus);
        }
        $digest = $this->value($info, 'digVal');
        if ($digest !== null && ! hash_equals($expected->digestValue, $digest)) {
            return $this->unknown('protocol_digest_mismatch', $status, $documentStatus);
        }
        $number = $this->value($info, 'nProt');
        if ($number === null || ($status !== '110' && $digest === null)) {
            return $this->unknown('protocol_evidence_incomplete', $status, $documentStatus);
        }

        return new NFeOperationResult($status === '110' ? NFeOperationState::Denied : NFeOperationState::Authorized,
            'document_protocol', $status, $documentStatus, protocol: $number, receivedAt: $this->value($info, 'dhRecbto'));
    }

    /**
     * Verified bounded protocol bytes for offline assembly; never proves provider transport or tenant authority.
     *
     * @return array{result: NFeOperationResult, xml: string}
     */
    public function authorizationProtocol(#[\SensitiveParameter] string $xml, NFeExpectedDocument $expected, string $operation, ?string $receipt = null): array
    {
        if (($operation === 'receipt') !== ($receipt !== null)) {
            throw new RuntimeException('Processed NFe receipt does not match operation.');
        }
        [$result, $rootName] = match ($operation) {
            'submission' => [$this->submission($xml, $expected), 'retEnviNFe'],
            'receipt' => [$this->receipt($xml, $expected, $receipt), 'retConsReciNFe'],
            'key' => [$this->key($xml, $expected), 'retConsSitNFe'],
            default => throw new RuntimeException('Invalid processed NFe evidence operation.'),
        };
        if ($result->state !== NFeOperationState::Authorized || ! in_array($result->documentStatus, ['100', '150'], true)
            || $result->protocol === null || ! preg_match('/\A(?:[0-9]{15}|[0-9]{17})\z/', $result->protocol)
            || trim($result->protocol, '0') === '' || $result->receivedAt === null) {
            throw new RuntimeException('Processed NFe requires verified authorization evidence.');
        }
        $root = $this->load($xml, $rootName);
        if ($root === null) {
            throw new RuntimeException('Processed NFe authorization payload is unavailable.');
        }
        $matching = [];
        foreach ($this->children($root, 'protNFe') as $protocol) {
            $info = NFeDocumentXml::child($protocol, 'infProt');
            if (NFeDocumentXml::value($info, 'chNFe') === $expected->accessKey) {
                $matching[] = $protocol;
            }
        }
        if (count($matching) !== 1) {
            throw new RuntimeException('Processed NFe protocol is missing or ambiguous.');
        }
        $protocolXml = $matching[0]->C14N(true, false);
        if (! is_string($protocolXml)) {
            throw new RuntimeException('Processed NFe protocol serialization failed.');
        }

        return ['result' => $result, 'xml' => $protocolXml];
    }

    /** No exception/URL/message from a transport is retained. Never retries. */
    public function transportFailure(): NFeOperationResult
    {
        return $this->unknown('transport_outcome_unknown');
    }

    private function interpret(string $xml, NFeExpectedDocument $expected, ?string $receipt): NFeOperationResult
    {
        $rootName = $receipt === null ? 'retEnviNFe' : 'retConsReciNFe';
        $root = $this->load($xml, $rootName);
        if ($root === null) {
            return $this->unknown('response_invalid');
        }
        if ($this->value($root, 'tpAmb') !== (string) $expected->environment) {
            return $this->unknown('response_environment_mismatch');
        }
        $status = $this->value($root, 'cStat');
        $protocols = $this->children($root, 'protNFe');
        $received = $this->children($root, 'infRec');
        if ($receipt !== null && $this->value($root, 'nRec') !== $receipt) {
            return $this->unknown('response_receipt_mismatch', $status);
        }
        if ($receipt === null && $status === '103' && count($received) === 1 && $protocols === []) {
            return new NFeOperationResult(NFeOperationState::Accepted, 'batch_received', $status,
                receipt: $this->value($received[0], 'nRec'), receivedAt: $this->value($root, 'dhRecbto'));
        }
        if ($receipt !== null && $status === '105' && $protocols === []) {
            return new NFeOperationResult(NFeOperationState::Pending, 'batch_processing', $status,
                receipt: $receipt, receivedAt: $this->value($root, 'dhRecbto'));
        }
        if ($status !== '104') {
            if ($protocols !== [] || $received !== []) {
                return $this->unknown('response_status_structure_mismatch', $status);
            }
            if ($this->isRejection($status)) {
                return new NFeOperationResult(NFeOperationState::Rejected, 'request_rejected', $status,
                    receipt: $receipt, rejectionScope: 'request');
            }

            return $this->unknown(in_array($status, self::RECONCILE_STATUSES, true)
                ? 'existing_or_uncertain_state_requires_reconciliation' : 'batch_status_unmapped', $status);
        }
        $matching = [];
        foreach ($protocols as $protocol) {
            $info = $this->children($protocol, 'infProt')[0]; // schema guarantees exactly one
            if ($this->value($info, 'chNFe') === $expected->accessKey) {
                $matching[] = $info;
            }
        }
        if (count($matching) !== 1) {
            return $this->unknown('document_protocol_missing_or_ambiguous', $status);
        }
        $info = $matching[0];
        if ($this->value($info, 'tpAmb') !== (string) $expected->environment) {
            return $this->unknown('protocol_environment_mismatch', $status);
        }
        $documentStatus = $this->value($info, 'cStat');
        $digest = $this->value($info, 'digVal');
        if ($digest !== null && ! hash_equals($expected->digestValue, $digest)) {
            return $this->unknown('protocol_digest_mismatch', $status, $documentStatus);
        }
        if (in_array($documentStatus, ['100', '150', '110'], true)) {
            $number = $this->value($info, 'nProt');
            if ($number === null || (in_array($documentStatus, ['100', '150'], true) && $digest === null)) {
                return $this->unknown('protocol_evidence_incomplete', $status, $documentStatus);
            }

            return new NFeOperationResult(in_array($documentStatus, ['100', '150'], true)
                ? NFeOperationState::Authorized : NFeOperationState::Denied, 'document_protocol', $status,
                $documentStatus, $receipt, $number, $this->value($info, 'dhRecbto'));
        }
        if ($this->isRejection($documentStatus)) {
            return new NFeOperationResult(NFeOperationState::Rejected, 'document_rejected', $status,
                $documentStatus, $receipt, receivedAt: $this->value($info, 'dhRecbto'), rejectionScope: 'document');
        }

        return $this->unknown(in_array($documentStatus, self::RECONCILE_STATUSES, true)
            ? 'existing_or_uncertain_state_requires_reconciliation' : 'document_status_unmapped', $status, $documentStatus);
    }

    private function isRejection(?string $status): bool
    {
        return in_array($status, NFeRejectionCodes::CODES, true) && ! in_array($status, self::RECONCILE_STATUSES, true);
    }

    private function load(string $xml, string $rootName): ?DOMElement
    {
        if ($xml === '' || strlen($xml) > self::MAX_BYTES || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            if (! $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS) || $dom->doctype !== null) {
                return null;
            }
            $root = $dom->documentElement;
            if (! $root instanceof DOMElement || ! $this->boundedTree($dom)) {
                return null;
            }
            if ($root->localName === 'Envelope') {
                $root = $this->soapPayload($root, $rootName);
            }
            if ($root === null || $root->localName !== $rootName || $root->namespaceURI !== self::NS) {
                return null;
            }
            // Validate only the exact payload selected from an optional SOAP envelope.
            $payload = new DOMDocument;
            $payload->appendChild($payload->importNode($root, true));
            if (! $payload->schemaValidate($this->schemaDirectory.'/'.$rootName.'_v4.00.xsd')) {
                return null;
            }

            return $root;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function soapPayload(DOMElement $envelope, string $rootName): ?DOMElement
    {
        $soap = $envelope->namespaceURI;
        if (! in_array($soap, ['http://www.w3.org/2003/05/soap-envelope', 'http://schemas.xmlsoap.org/soap/envelope/'], true)) {
            return null;
        }
        $bodies = [];
        $headers = 0;
        foreach ($envelope->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if ($child->namespaceURI !== $soap || ! in_array($child->localName, ['Header', 'Body'], true)) {
                    return null;
                }
                if ($child->localName === 'Body') {
                    $bodies[] = $child;
                } elseif (++$headers > 1 || $bodies !== []) {
                    return null;
                }
            }
        }
        if (count($bodies) !== 1) {
            return null;
        }
        $elements = static function (DOMElement $node): array {
            return array_values(array_filter(iterator_to_array($node->childNodes), static fn ($child) => $child instanceof DOMElement));
        };
        $body = $elements($bodies[0]);
        $service = match ($rootName) {
            'retEnviNFe' => 'NFeAutorizacao4',
            'retConsReciNFe' => 'NFeRetAutorizacao4',
            'retConsSitNFe' => 'NFeConsultaProtocolo4',
        };
        if (count($body) !== 1 || $body[0]->localName !== 'nfeResultMsg'
            || $body[0]->namespaceURI !== self::NS.'/wsdl/'.$service) {
            return null;
        }
        $payload = $elements($body[0]);

        return count($payload) === 1 ? $payload[0] : null;
    }

    private function boundedTree(DOMNode $node, int $depth = 0, int &$count = 0): bool
    {
        if (++$count > 8192 || $depth > 32 || $node->nodeType === XML_PI_NODE || $node->nodeType === XML_ENTITY_REF_NODE) {
            return false;
        }
        foreach ($node->childNodes as $child) {
            if (! $this->boundedTree($child, $depth + 1, $count)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<DOMElement> */
    private function children(DOMElement $parent, string $name): array
    {
        $result = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->namespaceURI === self::NS && $node->localName === $name) {
                $result[] = $node;
            }
        }

        return $result;
    }

    private function value(DOMElement $parent, string $name): ?string
    {
        $nodes = $this->children($parent, $name);

        return count($nodes) === 1 ? $nodes[0]->textContent : null;
    }

    private function unknown(string $reason, ?string $batch = null, ?string $document = null): NFeOperationResult
    {
        return new NFeOperationResult(NFeOperationState::Unknown, $reason, $batch, $document);
    }
}
