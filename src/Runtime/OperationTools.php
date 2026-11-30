<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use NFePHP\NFe\Tools;

/** Internal ephemeral NFePHP object; contains credentials and must not escape the operation. */
final class OperationTools extends Tools implements \JsonSerializable
{
    private ?\Closure $submissionGuard = null;

    private ?string $preparedRequestHash = null;

    private bool $submissionAttempted = false;

    /** Called only by the narrow client; guard runs after NFePHP validation, before SOAP. */
    public function submitPrepared(NFePreparedEmission $prepared, callable $beforeSend): string
    {
        if ($this->submissionAttempted) {
            throw new RuntimeException('Prepared submission already attempted in this operation.');
        }
        $this->submissionAttempted = true;
        $this->submissionGuard = \Closure::fromCallable($beforeSend);
        $this->preparedRequestHash = $prepared->requestHash;
        try {
            return $this->sefazEnviaLote([$prepared->signedXml()], $prepared->batchId, (int) $prepared->synchronous);
        } finally {
            $this->submissionGuard = null;
            $this->preparedRequestHash = null;
        }
    }

    protected function sendRequest(string $request, array $parameters = []): string
    {
        if ($this->submissionGuard !== null) {
            $payload = $parameters['nfeDadosMsg'] ?? null;
            if (! is_string($payload) || ! hash_equals($this->preparedRequestHash, hash('sha256', $payload))
                || $this->lastRequest !== $payload
                || $request !== '<nfeDadosMsg xmlns="'.$this->urlNamespace.'">'.$payload.'</nfeDadosMsg>') {
                throw new RuntimeException('NFe request differs from prepared bytes.');
            }
            $this->checkSoap();
            ($this->submissionGuard)();

            // Parent normalizes whitespace/encoding, which would alter retained evidence
            // and could shrink an oversized response before the interpreter's byte guard.
            return (string) $this->soap->send($this->urlService, $this->urlMethod, $this->urlAction,
                SOAP_1_2, $parameters, $this->soapnamespaces, $request, $this->objHeader);
        }

        return parent::sendRequest($request, $parameters);
    }

    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    public function __debugInfo(): array
    {
        return ['runtime' => '[REDACTED]'];
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Operation tools cannot be serialized.');
    }
}
