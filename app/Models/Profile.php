<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Profile extends Model
{
    protected $fillable = [
        'account_id', 'username', 'source', 'upstream_id', 'name', 'likes', 'revision', 'data',
        'last_attempt_at', 'last_success_at', 'last_failure_at', 'last_failure_code',
        'last_failure_message', 'next_refresh_at',
    ];

    protected function casts(): array
    {
        return [
            'likes' => 'integer',
            'revision' => 'integer',
            'data' => 'array',
            'last_attempt_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
            'last_failure_at' => 'immutable_datetime',
            'next_refresh_at' => 'immutable_datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function refreshes(): HasMany
    {
        return $this->hasMany(Refresh::class);
    }
}
