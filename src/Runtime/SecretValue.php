<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** In-memory only; never put these objects in a queue, log or snapshot. */
final class SecretValue
{
    public function __construct(#[\SensitiveParameter] private readonly string $value) {}

    public function reveal(): string
    {
        return $this->value;
    }

    public function __debugInfo(): array
    {
        return ['value' => '[REDACTED]'];
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Secret values cannot be serialized.');
    }
}
