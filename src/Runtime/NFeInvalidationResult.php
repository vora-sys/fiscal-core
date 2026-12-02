<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Interpretation only; the caller must establish trusted origin and current range authority. */
final class NFeInvalidationResult implements \JsonSerializable
{
    public function __construct(
        public readonly NFeInvalidationState $state,
        public readonly string $reason,
        public readonly ?string $status = null,
        public readonly ?string $protocol = null,
        public readonly ?string $receivedAt = null,
        public readonly ?string $signerFingerprint = null,
    ) {}

    /** Rejection does not prove a range is free and never authorizes retransmission. */
    public function requiresReconciliation(): bool
    {
        return $this->state !== NFeInvalidationState::Invalidated;
    }

    public function jsonSerialize(): array
    {
        return ['state' => $this->state->value, 'reason' => $this->reason, 'status' => $this->status,
            'requires_reconciliation' => $this->requiresReconciliation()];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }
}
