<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** Interpretation of supplied XML, NOT proof of trusted transport or tenant authority. */
final class NFeOperationResult implements \JsonSerializable
{
    public function __construct(
        public readonly NFeOperationState $state,
        public readonly string $reason,
        public readonly ?string $batchStatus = null,
        public readonly ?string $documentStatus = null,
        public readonly ?string $receipt = null,
        public readonly ?string $protocol = null,
        public readonly ?string $receivedAt = null,
        public readonly ?string $rejectionScope = null,
    ) {}

    /** No state in this DTO grants permission to retransmit an emission. */
    public function requiresReconciliation(): bool
    {
        return in_array($this->state, [NFeOperationState::Unknown, NFeOperationState::Accepted, NFeOperationState::Pending], true)
            || ($this->state === NFeOperationState::Rejected && $this->rejectionScope === 'request');
    }

    public function jsonSerialize(): array
    {
        return ['state' => $this->state->value, 'reason' => $this->reason,
            'batch_status' => $this->batchStatus, 'document_status' => $this->documentStatus,
            'requires_reconciliation' => $this->requiresReconciliation()];
    }

    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }
}
