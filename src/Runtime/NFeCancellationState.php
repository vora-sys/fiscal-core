<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** A cancellation outcome cannot be mistaken for emission authorization. */
enum NFeCancellationState: string
{
    case Registered = 'registered';
    case Rejected = 'rejected';
    case Unknown = 'unknown';
}
