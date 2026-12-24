<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use Searchable;

    protected $fillable = [
        'account_id', 'username', 'source', 'upstream_id', 'name', 'likes', 'validated_likes', 'validated_revision', 'revision', 'data',
        'last_attempt_at', 'last_success_at', 'last_failure_at', 'last_failure_code',
        'last_failure_message', 'next_refresh_at',
    ];

    protected function casts(): array
    {
        return [
            'likes' => 'integer',
            'validated_likes' => 'integer',
            'validated_revision' => 'integer',
            'revision' => 'integer',
            'data' => 'array',
            'last_attempt_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
            'last_failure_at' => 'immutable_datetime',
            'next_refresh_at' => 'immutable_datetime',
        ];
    }

    /** Scout database engine: LIKE on these columns. */
    public function toSearchableArray(): array
    {
        return ['username' => $this->username, 'name' => $this->name];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function refreshes(): HasMany
    {
        return $this->hasMany(Refresh::class);
    }

    public function latestRefresh(): HasOne
    {
        return $this->hasOne(Refresh::class)->latestOfMany('queued_at');
    }

    /** Stored likes are exactly what ProfileWriter accepted at this revision. */
    public function likesAreValidated(): bool
    {
        return $this->validated_revision !== null
            && $this->validated_revision === $this->revision
            && $this->validated_likes === $this->likes;
    }
}
