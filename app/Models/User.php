<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, HasUuids, Notifiable;

    protected $keyType = 'string';
    public $incrementing = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'is_active',
        'last_login_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'password' => 'hashed',
        ];
    }

    /**
     * Enforce strict single-admin system constraint.
     */
    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if (static::query()->count() >= 1) {
                throw new DomainException('Sistem Infor-Arsip hanya mengizinkan tepat satu akun Admin internal.');
            }
        });
    }

    /**
     * Always returns true as there is only one operational administrator.
     */
    public function isAdmin(): bool
    {
        return true;
    }

    /**
     * Get documents revoked by this administrator.
     */
    public function revokedDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'revoked_by_user_id');
    }
}
