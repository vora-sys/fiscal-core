<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;

/** Explicit operation configuration, including a complete schema name, never an alias. */
final class NFeConfiguration
{
    public function __construct(
        public readonly string $document,
        public readonly string $legalName,
        public readonly string $uf,
        public readonly int $environment,
        public readonly int $model,
        public readonly string $schema,
        public readonly string $xmlVersion,
        private readonly ?SecretValue $csc = null,
        private readonly ?string $cscId = null,
        public readonly ?string $qrCodeVersion = null,
    ) {
        if (! preg_match('/^(?:[0-9]{11}|[A-Z0-9]{12}[0-9]{2})$/D', $document)
            || trim($legalName) === '' || strlen($legalName) > 256
            || ! in_array($uf, explode(' ', 'AC AL AP AM BA CE DF ES GO MA MT MS MG PA PB PR PE PI RJ RN RS RO RR SC SP SE TO'), true)
            || ! in_array($environment, [1, 2], true) || ! in_array($model, [55, 65], true)
            || ! preg_match('/^PL_[0-9]+_V[0-9]+(?:\.[0-9]+)*$/D', $schema)
            || $xmlVersion !== '4.00') {
            throw new RuntimeException('Invalid explicit NFe configuration.');
        }

        if ($model === 65 && ($csc === null || trim($csc->reveal()) === ''
            || $cscId === null || ! preg_match('/^[0-9]{1,6}$/D', $cscId)
            || ! in_array($qrCodeVersion, ['200', '300'], true))) {
            throw new RuntimeException('NFCe requires explicit CSC, identifier and QR code version.');
        }
        if ($model === 55 && ($csc !== null || $cscId !== null || $qrCodeVersion !== null)) {
            throw new RuntimeException('NFCe options are not valid for NFe.');
        }
    }

    public function toToolsJson(DateTimeImmutable $at): string
    {
        return json_encode([
            'atualizacao' => $at->format(DATE_ATOM),
            'tpAmb' => $this->environment,
            'razaosocial' => $this->legalName,
            'cnpj' => $this->document,
            'siglaUF' => $this->uf,
            'schemes' => $this->schema,
            'versao' => $this->xmlVersion,
            'CSC' => $this->csc?->reveal(),
            'CSCid' => $this->cscId,
        ], JSON_THROW_ON_ERROR);
    }

    public function __debugInfo(): array
    {
        return ['model' => $this->model, 'environment' => $this->environment, 'schema' => $this->schema];
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Runtime configuration cannot be serialized.');
    }
}
