<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Profile */
class ProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $refresh = $this->refreshes()->latest('queued_at')->first();

        return [
            'username' => $this->username,
            'name' => $this->name,
            'upstream_id' => $this->upstream_id,
            'account' => $this->account->name,
            'source' => $this->source,
            'likes' => $this->likes,
            'revision' => $this->revision,
            'last_attempt_at' => $this->last_attempt_at?->toIso8601String(),
            'last_success_at' => $this->last_success_at?->toIso8601String(),
            'last_failure' => $this->last_failure_at ? [
                'at' => $this->last_failure_at->toIso8601String(),
                'code' => $this->last_failure_code,
                'message' => $this->last_failure_message,
            ] : null,
            'next_refresh_at' => $this->next_refresh_at?->toIso8601String(),
            'last_refresh' => $refresh ? RefreshResource::make($refresh)->resolve($request) : null,
            'upstream_data' => $this->data,
        ];
    }
}
