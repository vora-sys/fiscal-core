<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Raw event response, not a document protocol or tenant-authorized ledger transition. */
final class NFeCorrectionObservation implements \JsonSerializable
{
    public readonly ?string $responseHash;

    public readonly ?int $responseBytes;

    private readonly ?string $response;

    public function __construct(public readonly NFeCorrectionResult $result, #[\SensitiveParameter] ?string $response)
    {
        $this->responseHash = $response === null ? null : hash('sha256', $response);
        $this->responseBytes = $response === null ? null : strlen($response);
        $this->response = $response !== null && strlen($response) <= NFeCorrectionInterpreter::MAX_BYTES ? $response : null;
    }

    public function responseXml(): ?string
    {
        return $this->response;
    }

    public function jsonSerialize(): array
    {
        return ['result' => $this->result->jsonSerialize(), 'response_hash' => $this->responseHash, 'response_bytes' => $this->responseBytes];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('NFe correction observation cannot be serialized.');
    }
}
