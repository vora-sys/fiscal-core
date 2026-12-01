<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** XML interpretation only. Caller must prove trusted origin and current authority. */
final class NFeCancellationResult implements \JsonSerializable
{
    public function __construct(
        public readonly NFeCancellationState $state,
        public readonly string $reason,
        public readonly ?string $batchStatus = null,
        public readonly ?string $eventStatus = null,
        public readonly ?string $protocol = null,
        public readonly ?string $registeredAt = null,
    ) {}

    /** No outcome here grants permission to retry or changes stock/finance. */
    public function requiresReconciliation(): bool
    {
        // Rejection closes only this request; it does not establish the document's current state.
        return $this->state !== NFeCancellationState::Registered;
    }

    public function jsonSerialize(): array
    {
        return ['state' => $this->state->value, 'reason' => $this->reason,
            'batch_status' => $this->batchStatus, 'event_status' => $this->eventStatus,
            'requires_reconciliation' => $this->requiresReconciliation()];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }
}
