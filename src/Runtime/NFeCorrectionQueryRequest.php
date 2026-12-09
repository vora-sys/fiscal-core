<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Caller-owned retained event and original invoice identity, never inferred from a query response. */
final class NFeCorrectionQueryRequest implements \JsonSerializable
{
    public function __construct(
        public readonly NFePreparedCorrection $prepared,
        public readonly NFeExpectedDocument $document,
        public readonly string $authorizationProtocol,
    ) {
        if ($document->accessKey !== $prepared->expected->accessKey || $document->environment !== $prepared->expected->environment
            || ! preg_match('/^(?:[0-9]{15}|[0-9]{17})$/D', $authorizationProtocol) || trim($authorizationProtocol, '0') === '') {
            throw new RuntimeException('Invalid explicit correction query identity.');
        }
    }

    public function assertConfiguration(NFeConfiguration $configuration): void
    {
        $this->prepared->assertConfiguration($configuration);
        $this->document->assertConfiguration($configuration);
    }

    public function jsonSerialize(): array
    {
        return ['event_type' => '110110', 'sequence' => $this->prepared->expected->sequence, 'environment' => $this->document->environment];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Correction query request cannot be serialized.');
    }
}
