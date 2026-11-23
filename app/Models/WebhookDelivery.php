<?php

namespace App\Models;

use App\Enums\WebhookState;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookDelivery extends Model
{
    use HasFactory, HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'issuance_attempt_id',
        'event_id',
        'event_type',
        'state',
        'attempt_count',
        'last_error_code',
        'last_error_message',
        'next_attempt_at',
    ];

    protected function casts(): array
    {
        return [
            'state' => WebhookState::class,
            'attempt_count' => 'integer',
            'next_attempt_at' => 'datetime',
        ];
    }

    public function issuanceAttempt(): BelongsTo
    {
        return $this->belongsTo(IssuanceAttempt::class, 'issuance_attempt_id');
    }
}
