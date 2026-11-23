<?php

namespace App\Models;

use App\Enums\SecuritySeverity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityEvent extends Model
{
    use HasFactory, HasUuids;

    public $timestamps = false;
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'application_id',
        'category',
        'severity',
        'source_fingerprint',
        'action_taken',
        'resolved_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'severity' => SecuritySeverity::class,
            'resolved_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(IntegratedApplication::class, 'application_id');
    }
}
