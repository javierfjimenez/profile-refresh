<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/profiles/{username}', [ProfileController::class, 'show'])->name('profiles.show');

// Each refresh may cost an upstream credit.
Route::post('/profiles/{username}/refresh', [ProfileController::class, 'refresh'])
    ->middleware('throttle:10,1')
    ->name('profiles.refresh');
