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

    private bool $rawQuery = false;

    private bool $queryAttempted = false;

    private ?\Closure $queryGuard = null;

    private bool $eventAttempted = false;

    private bool $invalidationAttempted = false;

    /** Exact signed range request; callback must durably fence the range before SOAP. */
    public function invalidatePrepared(NFePreparedInvalidation $prepared, NFeConfiguration $configuration, callable $beforeSend): string
    {
        if ($this->invalidationAttempted) {
            throw new RuntimeException('Prepared invalidation already attempted in this operation.');
        }
        $this->invalidationAttempted = true;
        $prepared->assertConfiguration($configuration);
        if (! empty($this->contingency->type) || (int) $this->modelo !== $configuration->model
            || (int) $this->tpAmb !== $configuration->environment || (string) $this->config->cnpj !== $configuration->document
            || (string) $this->config->siglaUF !== $configuration->uf || (string) $this->config->razaosocial !== $configuration->legalName
            || (string) $this->config->schemes !== $configuration->schema || (string) $this->config->versao !== $configuration->xmlVersion) {
            throw new RuntimeException('Prepared invalidation requires matching normal operation context.');
        }
        $this->servico('NfeInutilizacao', $configuration->uf, $configuration->environment);
        if ($this->urlVersion !== '4.00' || $this->urlOperation !== 'NFeInutilizacao4' || $this->urlMethod !== 'nfeInutilizacaoNF') {
            throw new RuntimeException('Unsupported prepared invalidation service contract.');
        }
        $payload = $prepared->requestXml();
        if (! hash_equals($prepared->requestHash, hash('sha256', $payload))) {
            throw new RuntimeException('Invalidation request differs from prepared bytes.');
        }
        $this->lastRequest = $payload;
        $parameters = ['nfeDadosMsg' => $payload];
        $body = '<nfeDadosMsg xmlns="'.$this->urlNamespace.'">'.$payload.'</nfeDadosMsg>';
        $this->checkSoap();
        $beforeSend($prepared->requestHash);

        return (string) $this->soap->send($this->urlService, $this->urlMethod, $this->urlAction,
            SOAP_1_2, $parameters, $this->soapnamespaces, $body, $this->objHeader);
    }

    /** Exact already-signed event: never rebuild/truncate justification, change time or choose a new batch. */
    public function cancelPrepared(NFePreparedCancellation $prepared, callable $beforeSend): string
    {
        return $this->sendPreparedEvent($prepared, $beforeSend, 'cancellation');
    }

    public function correctPrepared(NFePreparedCorrection $prepared, callable $beforeSend): string
    {
        return $this->sendPreparedEvent($prepared, $beforeSend, 'correction');
    }

    private function sendPreparedEvent(NFePreparedCancellation|NFePreparedCorrection $prepared, callable $beforeSend, string $kind): string
    {
        if ($this->eventAttempted) {
            throw new RuntimeException('Prepared '.$kind.' already attempted in this operation.');
        }
        $this->eventAttempted = true;
        if ((int) $this->modelo !== 55 || ! empty($this->contingency->type)) {
            throw new RuntimeException('Prepared '.$kind.' requires normal model55 runtime.');
        }
        $configuration = new NFeConfiguration((string) $this->config->cnpj, (string) $this->config->razaosocial,
            (string) $this->config->siglaUF, (int) $this->tpAmb, 55, (string) $this->config->schemes, (string) $this->config->versao);
        $prepared->assertConfiguration($configuration);
        $uf = $this->validKeyByUF($prepared->expected->accessKey);
        $this->servico('RecepcaoEvento', $uf, $this->tpAmb);
        if ($this->urlVersion !== '1.00' || $this->urlOperation !== 'NFeRecepcaoEvento4' || $this->urlMethod !== 'nfeRecepcaoEvento') {
            throw new RuntimeException('Unsupported prepared '.$kind.' service contract.');
        }
        $payload = $prepared->requestXml();
        if (! hash_equals($prepared->requestHash, hash('sha256', $payload))) {
            throw new RuntimeException(ucfirst($kind).' request differs from prepared bytes.');
        }
        $this->lastRequest = $payload;
        $parameters = ['nfeDadosMsg' => $payload];
        $body = '<nfeDadosMsg xmlns="'.$this->urlNamespace.'">'.$payload.'</nfeDadosMsg>';
        $this->checkSoap();
        $beforeSend($prepared->requestHash);

        // Preserve the exact raw response; parent sendRequest normalizes whitespace/encoding.
        return (string) $this->soap->send($this->urlService, $this->urlMethod, $this->urlAction,
            SOAP_1_2, $parameters, $this->soapnamespaces, $body, $this->objHeader);
    }

    /** Keep exactly the bytes delivered by SOAP, including invalid/oversized bodies. */
    public function queryReceipt(string $receipt, int $environment, callable $beforeQuery): string
    {
        return $this->queryRaw(fn (): string => $this->sefazConsultaRecibo($receipt, $environment), $beforeQuery);
    }

    public function queryKey(string $key, int $environment, callable $beforeQuery): string
    {
        return $this->queryRaw(fn (): string => $this->sefazConsultaChave($key, $environment), $beforeQuery);
    }

    private function queryRaw(\Closure $query, callable $beforeQuery): string
    {
        if ($this->queryAttempted) {
            throw new RuntimeException('NFe query already attempted in this operation.');
        }
        $this->queryAttempted = true;
        $this->rawQuery = true;
        $this->queryGuard = \Closure::fromCallable($beforeQuery);
        try {
            return $query();
        } finally {
            $this->rawQuery = false;
            $this->queryGuard = null;
        }
    }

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

        if ($this->rawQuery) {
            $payload = $parameters['nfeDadosMsg'] ?? null;
            if (! is_string($payload) || $this->lastRequest !== $payload
                || $request !== '<nfeDadosMsg xmlns="'.$this->urlNamespace.'">'.$payload.'</nfeDadosMsg>') {
                throw new RuntimeException('NFe query request differs from validated bytes.');
            }
            $this->checkSoap();
            ($this->queryGuard)(hash('sha256', $payload));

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
