<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Pure offline representation from signed document and matching physical authorization evidence. */
final class NFeProcessedEmission implements \JsonSerializable
{
    private function __construct(
        #[\SensitiveParameter] private readonly string $xml,
        public readonly string $sha256,
        public readonly string $protocol,
        public readonly string $receivedAt,
    ) {}

    public static function fromSubmissionResponse(NFePreparedEmission $prepared, #[\SensitiveParameter] string $response): self
    {
        return self::assemble($prepared, $response, 'submission');
    }

    public static function fromReceiptResponse(NFePreparedEmission $prepared, #[\SensitiveParameter] string $response, string $receipt): self
    {
        return self::assemble($prepared, $response, 'receipt', $receipt);
    }

    public static function fromKeyResponse(NFePreparedEmission $prepared, #[\SensitiveParameter] string $response): self
    {
        return self::assemble($prepared, $response, 'key');
    }

    private static function assemble(NFePreparedEmission $prepared, #[\SensitiveParameter] string $response, string $operation, ?string $receipt = null): self
    {
        $evidence = (new NFeResponseInterpreter($prepared->schema))->authorizationProtocol($response, $prepared->expected, $operation, $receipt);
        // Do not import or serialize the signed NFe: its inclusive XMLDSig must survive the final ancestor context.
        $xml = '<nfeProc xmlns="'.NFeDocumentXml::NS.'" versao="4.00">'.$prepared->signedXml().$evidence['xml'].'</nfeProc>';
        $dom = NFeDocumentXml::loadProcessed($xml);
        NFeDocumentXml::validate($dom, $prepared->schema, 'procNFe');
        $prepared->assertEmbeddedSignature(NFeDocumentXml::child($dom->documentElement, 'NFe'));
        $result = $evidence['result'];

        return new self($xml, hash('sha256', $xml), $result->protocol, $result->receivedAt);
    }

    public function xml(): string
    {
        return $this->xml;
    }

    public function jsonSerialize(): array
    {
        return ['processed_emission' => true, 'sha256' => $this->sha256, 'bytes' => strlen($this->xml)];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Processed NFe cannot be serialized.');
    }
}
