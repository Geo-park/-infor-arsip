<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Document extends Model
{
    use HasFactory, HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'application_id',
        'source_document_id',
        'approval_ref',
        'idempotency_key',
        'document_number',
        'document_type',
        'applicant_name',
        'applicant_reference',
        'verification_token_hash',
        'final_pdf_path',
        'final_pdf_sha256',
        'status',
        'issued_at',
        'revoked_at',
        'revoked_by_user_id',
        'revocation_reason',
    ];

    protected function casts(): array
    {
        return [
            'document_type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'issued_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Prevent deletion of official permanent archives.
     */
    protected static function booted(): void
    {
        static::deleting(function (Document $document) {
            throw new DomainException('Dokumen arsip resmi yang telah terbit bersifat permanen dan tidak boleh dihapus dari basis data.');
        });
    }

    public function isIssued(): bool
    {
        return $this->status === DocumentStatus::ISSUED;
    }

    public function isRevoked(): bool
    {
        return $this->status === DocumentStatus::REVOKED;
    }

    public function revoke(string $reason, User $revokedBy): void
    {
        if (trim($reason) === '') {
            throw new DomainException('Alasan pencabutan dokumen wajib diisi.');
        }

        $this->update([
            'status' => DocumentStatus::REVOKED,
            'revoked_at' => now(),
            'revoked_by_user_id' => $revokedBy->id,
            'revocation_reason' => $reason,
        ]);
    }

    public function scopeIssued(Builder $query): Builder
    {
        return $query->where('status', DocumentStatus::ISSUED->value);
    }

    public function scopeRevoked(Builder $query): Builder
    {
        return $query->where('status', DocumentStatus::REVOKED->value);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(IntegratedApplication::class, 'application_id');
    }

    public function approval(): HasOne
    {
        return $this->hasOne(DocumentApproval::class, 'document_id');
    }

    public function documentApproval(): HasOne
    {
        return $this->hasOne(DocumentApproval::class, 'document_id');
    }

    public function issuanceAttempts(): HasMany
    {
        return $this->hasMany(IssuanceAttempt::class, 'document_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'document_id');
    }
}
