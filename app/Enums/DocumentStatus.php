<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case ISSUED = 'issued';
    case REVOKED = 'revoked';
}
