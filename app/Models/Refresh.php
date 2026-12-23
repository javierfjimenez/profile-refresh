<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Refresh extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const SUPERSEDED = 'superseded';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    protected $fillable = [
        'account_id', 'profile_id', 'status', 'active_key', 'upstream_attempts',
        'rate_limited_count', 'transient_count', 'invalid_count',
        'queued_at', 'finished_at', 'expires_at', 'failure_code',
    ];

    protected function casts(): array
    {
        return [
            'queued_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }
}
