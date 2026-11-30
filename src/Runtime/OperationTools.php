<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use NFePHP\NFe\Tools;

/** Internal ephemeral NFePHP object; contains credentials and must not escape the operation. */
final class OperationTools extends Tools implements \JsonSerializable
{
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
