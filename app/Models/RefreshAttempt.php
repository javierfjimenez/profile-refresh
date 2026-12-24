<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RefreshAttempt extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'refresh_id', 'job_uuid', 'delivery', 'outcome', 'http_status', 'likes',
        'revision', 'duration_ms', 'retry_delay',
    ];

    // Not named refresh(): that would shadow Model::refresh(), which reloads the model.
    public function refreshRequest(): BelongsTo
    {
        return $this->belongsTo(Refresh::class, 'refresh_id');
    }
}
