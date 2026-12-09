<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

enum NFeInvalidationState: string
{
    case Invalidated = 'invalidated';
    case Rejected = 'rejected';
    case Unknown = 'unknown';
}
