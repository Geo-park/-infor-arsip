<?php

namespace App\Enums;

enum IssuanceState: string
{
    case RECEIVED = 'received';
    case PROCESSING = 'processing';
    case ISSUED = 'issued';
    case FAILED = 'failed';
    case UNKNOWN = 'unknown';
}
