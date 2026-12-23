<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function __invoke(Request $request): View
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
        ]);
    }
}
