<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Keys;
use NFePHP\Common\UFList;

/** Explicit event110110 facts. Legal scope/cumulative text and tenant authority belong to the caller. */
final class NFeCorrectionRequest implements \JsonSerializable
{
    public function __construct(
        public readonly string $accessKey,
        public readonly int $environment,
        public readonly int $sequence,
        public readonly string $batchId,
        public readonly string $occurredAt,
        #[\SensitiveParameter] public readonly string $correction,
    ) {
        $date = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+-][0-9]{2}:[0-9]{2}\z/', $occurredAt)
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $occurredAt) : false;
        if (! preg_match('/^[0-9]{6}[A-Z0-9]{12}[0-9]{26}$/D', $accessKey) || ! Keys::isValid($accessKey)
            || substr($accessKey, 20, 2) !== '55' || ! in_array($environment, [1, 2], true)
            || $sequence < 1 || $sequence > 20 || ! preg_match('/^[0-9]{1,15}$/D', $batchId)
            || ! $date || $date->format('Y-m-d\TH:i:sP') !== $occurredAt
            || preg_match('/\A[^\x00-\x1F\x7F]{15,1000}\z/u', $correction) !== 1
            || trim($correction) !== $correction) {
            throw new RuntimeException('Invalid explicit NFe correction request.');
        }
    }

    public function eventId(): string
    {
        return 'ID110110'.$this->accessKey.str_pad((string) $this->sequence, 2, '0', STR_PAD_LEFT);
    }

    public function assertConfiguration(NFeConfiguration $configuration): void
    {
        if ($configuration->model !== 55 || $configuration->environment !== $this->environment
            || substr($this->accessKey, 6, 14) !== str_pad($configuration->document, 14, '0', STR_PAD_LEFT)
            || substr($this->accessKey, 0, 2) !== (string) UFList::getCodeByUF($configuration->uf)) {
            throw new RuntimeException('Correction does not match operation configuration.');
        }
    }

    public function jsonSerialize(): array
    {
        return ['correction' => '[REDACTED]', 'event_type' => '110110', 'sequence' => $this->sequence, 'environment' => $this->environment];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('NFe correction request cannot be serialized.');
    }
}
