<?php

namespace App\Enums;

enum WebhookState: string
{
    case PENDING = 'pending';
    case DELIVERED = 'delivered';
    case RETRYING = 'retrying';
    case FAILED = 'failed';
}
