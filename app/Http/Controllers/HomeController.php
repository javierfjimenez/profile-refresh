<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

class HomeController extends Controller
{
    public function __invoke(Request $request, MasterSupervisorRepository $supervisors): View
    {
        $q = trim((string) $request->query('q', ''));
        $scope = fn ($query) => $query->with(['account', 'latestRefresh'])->orderByDesc('likes');

        $profiles = $q === ''
            ? $scope(Profile::query())->paginate(20)
            : Profile::search($q)->query($scope)->paginate(20);

        return view('home', [
            'profiles' => $profiles->withQueryString(),
            'q' => $q,
            'total' => Profile::count(),
            'horizonRunning' => $this->horizonRunning($supervisors),
        ]);
    }

    /** Redis down means no workers either: show the notice instead of failing the page. */
    private function horizonRunning(MasterSupervisorRepository $supervisors): bool
    {
        try {
            return $supervisors->all() !== [];
        } catch (Throwable) {
            return false;
        }
    }
}
