<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProfileResource;
use App\Http\Resources\RefreshResource;
use App\Models\Profile;
use App\Models\Refresh;
use App\Profiles\RefreshScheduler;
use App\Refresh\RefreshDispatcher;
use Illuminate\Http\JsonResponse;

class ProfileController extends Controller
{
    public function show(string $username): ProfileResource
    {
        return ProfileResource::make($this->find($username));
    }

    /** Tracked profiles only: an open endpoint must not spend credits on arbitrary usernames. */
    public function refresh(string $username, RefreshScheduler $scheduler, RefreshDispatcher $dispatcher): JsonResponse
    {
        $profile = $this->find($username);
        $refresh = $scheduler->request($profile);

        if ($refresh === null) {
            $pending = Refresh::where('active_key', $profile->id)->firstOrFail();

            return response()->json(['queued' => false, 'reason' => 'already_pending', 'refresh' => RefreshResource::make($pending)], 200);
        }

        $dispatcher->dispatch($refresh);

        return response()->json(['queued' => true, 'refresh' => RefreshResource::make($refresh->fresh())], 202);
    }

    private function find(string $username): Profile
    {
        return Profile::with('account')->where('username', $username)->firstOrFail();
    }
}
