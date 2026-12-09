<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

enum NFeOperationState: string
{
    case Accepted = 'accepted';
    case Pending = 'pending';
    case Authorized = 'authorized';
    case Rejected = 'rejected';
    case Denied = 'denied';
    case Unknown = 'unknown';
}
