<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Refresh */
class RefreshResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'failure_code' => $this->failure_code,
            'upstream_attempts' => $this->upstream_attempts,
            'queued_at' => $this->queued_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'attempts' => $this->attempts()->orderBy('id')->get()->map(fn ($a) => [
                'at' => $a->created_at?->toIso8601String(),
                'delivery' => $a->delivery,
                'outcome' => $a->outcome,
                'http_status' => $a->http_status,
                'revision' => $a->revision,
                'duration_ms' => $a->duration_ms,
                'retry_delay' => $a->retry_delay,
            ])->all(),
        ];
    }
}
