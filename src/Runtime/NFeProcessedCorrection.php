<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DOMElement;

/** Offline export from physically verified registration evidence; never sends or changes fiscal state. */
final class NFeProcessedCorrection implements \JsonSerializable
{
    private function __construct(
        #[\SensitiveParameter] private readonly string $xml,
        public readonly string $sha256,
        public readonly string $protocol,
        public readonly string $registeredAt,
    ) {}

    public static function fromEventResponse(NFePreparedCorrection $prepared, #[\SensitiveParameter] string $response): self
    {
        $result = (new NFeCorrectionInterpreter($prepared->schema))->interpret($response, $prepared->expected);
        self::registered($result);
        $dom = NFeCorrectionXml::load($response, 'retEnvEvento', NFeCorrectionInterpreter::MAX_BYTES, true);
        $events = NFeDocumentXml::children($dom->documentElement, 'retEvento');
        if (count($events) !== 1) {
            throw new RuntimeException('Processed correction requires exactly one registered event.');
        }

        return self::assemble($prepared, $events[0], $result);
    }

    public static function fromQueryResponse(NFeCorrectionQueryRequest $query, #[\SensitiveParameter] string $response): self
    {
        $prepared = $query->prepared;
        $result = (new NFeCorrectionQueryInterpreter($prepared->schema))->interpret($response, $query);
        self::registered($result);
        $dom = NFeEventXml::load($response, 'retConsSitNFe', NFeCorrectionInterpreter::MAX_BYTES, true, 'NFeConsultaProtocolo4');
        $selected = [];
        foreach (NFeDocumentXml::children($dom->documentElement, 'procEventoNFe') as $proc) {
            $ret = NFeDocumentXml::child($proc, 'retEvento');
            $info = NFeDocumentXml::child($ret, 'infEvento');
            if (NFeDocumentXml::value($info, 'tpEvento') === '110110'
                && NFeDocumentXml::value($info, 'nSeqEvento') === (string) $prepared->expected->sequence
                && NFeDocumentXml::value($info, 'chNFe') === $prepared->expected->accessKey
                && NFeDocumentXml::value($info, 'tpAmb') === (string) $prepared->expected->environment) {
                $selected[] = $ret;
            }
        }
        if (count($selected) !== 1) {
            throw new RuntimeException('Processed correction query event is missing or ambiguous.');
        }

        return self::assemble($prepared, $selected[0], $result);
    }

    /** @return array{string, string} */
    private static function registered(NFeCorrectionResult $result): array
    {
        if ($result->state !== NFeCorrectionState::Registered || $result->protocol === null || $result->registeredAt === null) {
            throw new RuntimeException('Processed correction requires verified registration evidence.');
        }

        return [$result->protocol, $result->registeredAt];
    }

    private static function assemble(NFePreparedCorrection $prepared, DOMElement $ret, NFeCorrectionResult $result): self
    {
        // Keep the original signed event bytes; importing DOM nodes can rewrite XMLDSig prefixes.
        $returnXml = $ret->C14N(true, false);
        if (! is_string($returnXml)) {
            throw new RuntimeException('Processed correction return serialization failed.');
        }
        $xml = '<procEventoNFe xmlns="'.NFeDocumentXml::NS.'" versao="1.00">'.$prepared->signedXml().$returnXml.'</procEventoNFe>';
        $dom = NFeCorrectionXml::load($xml, 'procEventoNFe', NFeCorrectionInterpreter::MAX_BYTES);
        NFeCorrectionXml::validate($dom, $prepared->schema, 'procCCeNFe');
        $event = NFeDocumentXml::child($dom->documentElement, 'evento');
        $info = NFeDocumentXml::child($event, 'infEvento');
        $fingerprint = NFeEventSignature::verify($event, $info, $prepared->expected->eventId());
        if (! hash_equals($prepared->signerFingerprint, $fingerprint)) {
            throw new RuntimeException('Processed correction signature changed.');
        }

        [$protocol, $registeredAt] = self::registered($result);

        return new self($xml, hash('sha256', $xml), $protocol, $registeredAt);
    }

    public function xml(): string
    {
        return $this->xml;
    }

    public function jsonSerialize(): array
    {
        return ['processed_correction' => true, 'sha256' => $this->sha256, 'bytes' => strlen($this->xml)];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Processed correction cannot be serialized.');
    }
}
