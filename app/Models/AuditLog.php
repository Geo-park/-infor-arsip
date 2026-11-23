<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    use HasFactory, HasUuids;

    public $timestamps = false;
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'actor_type',
        'actor_id',
        'document_id',
        'issuance_attempt_id',
        'event_type',
        'context_sanitized',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'context_sanitized' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Enforce append-only integrity for audit logs.
     */
    protected static function booted(): void
    {
        static::updating(function () {
            throw new DomainException('Audit log bersifat immutable dan tidak boleh diubah.');
        });

        static::deleting(function () {
            throw new DomainException('Audit log bersifat append-only dan tidak boleh dihapus.');
        });
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function issuanceAttempt(): BelongsTo
    {
        return $this->belongsTo(IssuanceAttempt::class, 'issuance_attempt_id');
    }
}
