<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

/** A correction outcome cannot be mistaken for emission authorization. */
enum NFeCorrectionState: string
{
    case Registered = 'registered';
    case Rejected = 'rejected';
    case Unknown = 'unknown';
}
