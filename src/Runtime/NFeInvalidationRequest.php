<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use NFePHP\Common\UFList;

/** Explicit range identity; number ownership, chronology and tenant authority belong to the caller. */
final class NFeInvalidationRequest implements \JsonSerializable
{
    public function __construct(
        public readonly string $issuerDocument,
        public readonly string $uf,
        public readonly int $environment,
        public readonly int $model,
        public readonly int $year,
        public readonly int $series,
        public readonly int $firstNumber,
        public readonly int $lastNumber,
        #[\SensitiveParameter] public readonly string $justification,
    ) {
        if (! preg_match('/\A[A-Z0-9]{12}[0-9]{2}\z/', $issuerDocument)
            || ! in_array($uf, explode(' ', 'AC AL AP AM BA CE DF ES GO MA MT MS MG PA PB PR PE PI RJ RN RS RO RR SC SP SE TO'), true)
            || ! in_array($environment, [1, 2], true) || ! in_array($model, [55, 65], true)
            || $year < 2006 || $year > 2099 || $series < 0 || $series > 999
            || $firstNumber < 1 || $lastNumber > 999999999 || $firstNumber > $lastNumber
            || preg_match('/\A[^\x00-\x1F\x7F<>]{15,255}\z/u', $justification) !== 1
            || trim($justification) !== $justification) {
            throw new RuntimeException('Invalid explicit NFe invalidation request.');
        }
    }

    public function requestId(): string
    {
        return 'ID'.UFList::getCodeByUF($this->uf).substr((string) $this->year, -2).$this->issuerDocument.$this->model
            .str_pad((string) $this->series, 3, '0', STR_PAD_LEFT)
            .str_pad((string) $this->firstNumber, 9, '0', STR_PAD_LEFT)
            .str_pad((string) $this->lastNumber, 9, '0', STR_PAD_LEFT);
    }

    public function assertConfiguration(NFeConfiguration $configuration): void
    {
        if ($configuration->document !== $this->issuerDocument || $configuration->uf !== $this->uf
            || $configuration->model !== $this->model || $configuration->environment !== $this->environment) {
            throw new RuntimeException('Invalidation does not match operation configuration.');
        }
    }

    public function jsonSerialize(): array
    {
        return ['invalidation' => true, 'model' => $this->model, 'environment' => $this->environment, 'justification' => '[REDACTED]'];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('NFe invalidation request cannot be serialized.');
    }
}
