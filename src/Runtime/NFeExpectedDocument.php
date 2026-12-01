<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use NFePHP\Common\Keys;
use NFePHP\Common\UFList;

/** Identity must come from the caller's prepared document, never from a response. */
final class NFeExpectedDocument implements \JsonSerializable
{
    public function __construct(
        public readonly string $accessKey,
        public readonly int $environment,
        public readonly string $digestValue,
    ) {
        $digest = base64_decode($digestValue, true);
        if (! Keys::isValid($accessKey) || ! in_array(substr($accessKey, 20, 2), ['55', '65'], true)
            || ! in_array($environment, [1, 2], true)
            || $digest === false || strlen($digest) !== 20 || base64_encode($digest) !== $digestValue) {
            throw new RuntimeException('Invalid expected NFe identity.');
        }
    }

    public function __debugInfo(): array
    {
        return ['identity' => '[REDACTED]', 'environment' => $this->environment];
    }

    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    public function assertConfiguration(NFeConfiguration $configuration): void
    {
        if ($this->environment !== $configuration->environment
            || substr($this->accessKey, 20, 2) !== (string) $configuration->model
            || substr($this->accessKey, 6, 14) !== str_pad($configuration->document, 14, '0', STR_PAD_LEFT)
            || substr($this->accessKey, 0, 2) !== (string) UFList::getCodeByUF($configuration->uf)) {
            throw new RuntimeException('Expected document does not match operation configuration.');
        }
    }
}
