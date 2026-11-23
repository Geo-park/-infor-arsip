<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class IntegratedApplication extends Model
{
    use HasFactory, HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'code',
        'name',
        'credential_hash',
        'webhook_secret',
        'webhook_url',
        'is_active',
        'revoked_at',
        'last_used_at',
    ];

    protected $hidden = [
        'credential_hash',
        'webhook_secret',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->is_active && is_null($this->revoked_at);
    }

    public function isRevoked(): bool
    {
        return !is_null($this->revoked_at);
    }

    public function verifyApiKey(string $rawApiKey): bool
    {
        if (!$this->isActive()) {
            return false;
        }

        return hash_equals($this->credential_hash, hash('sha256', $rawApiKey));
    }

    public function setApiKey(string $rawApiKey): void
    {
        $this->credential_hash = hash('sha256', $rawApiKey);
    }

    public function setWebhookSecret(string $rawSecret): void
    {
        $this->webhook_secret = Crypt::encryptString($rawSecret);
    }

    public function getDecryptedWebhookSecret(): ?string
    {
        if (empty($this->webhook_secret)) {
            return null;
        }

        try {
            return Crypt::decryptString($this->webhook_secret);
        } catch (\Throwable) {
            return null;
        }
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'application_id');
    }

    public function issuanceAttempts(): HasMany
    {
        return $this->hasMany(IssuanceAttempt::class, 'application_id');
    }

    public function securityEvents(): HasMany
    {
        return $this->hasMany(SecurityEvent::class, 'application_id');
    }
}
