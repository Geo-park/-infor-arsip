<?php

namespace App\Models;

use App\Enums\IssuanceState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IssuanceAttempt extends Model
{
    use HasFactory, HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'application_id',
        'source_document_id',
        'approval_ref',
        'idempotency_key',
        'request_fingerprint',
        'payload',
        'document_id',
        'state',
        'failure_code',
        'failure_reason',
        'failed_at',
    ];

    protected function casts(): array
    {
        return [
            'state' => IssuanceState::class,
            'payload' => 'array',
            'failed_at' => 'datetime',
        ];
    }

    public function markProcessing(): void
    {
        $this->update(['state' => IssuanceState::PROCESSING]);
    }

    public function markIssued(Document $document): void
    {
        $this->update([
            'state' => IssuanceState::ISSUED,
            'document_id' => $document->id,
        ]);
    }

    public function markFailed(string $code, string $reason): void
    {
        $this->update([
            'state' => IssuanceState::FAILED,
            'failure_code' => $code,
            'failure_reason' => $reason,
            'failed_at' => now(),
        ]);
    }

    public function markUnknown(): void
    {
        $this->update(['state' => IssuanceState::UNKNOWN]);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereIn('state', [
            IssuanceState::RECEIVED->value,
            IssuanceState::PROCESSING->value,
        ]);
    }

    public function scopeIssued(Builder $query): Builder
    {
        return $query->where('state', IssuanceState::ISSUED->value);
    }

    public function scopeFailed(Builder $query): Builder
    {
        return $query->where('state', IssuanceState::FAILED->value);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(IntegratedApplication::class, 'application_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'issuance_attempt_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'issuance_attempt_id');
    }
}
