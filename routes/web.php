<?php

use App\Http\Controllers\EligibilityController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:identity-profile')->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'verified'])->prefix('admin/eligibility')->group(function () {
    Route::get('/', [EligibilityController::class, 'index'])
        ->middleware('throttle:eligibility-read')->name('eligibility.index');
    Route::get('/{user}', [EligibilityController::class, 'show'])
        ->where('user', '[1-9][0-9]{0,19}')
        ->middleware('throttle:eligibility-read')->name('eligibility.show');
    Route::post('/{user}', [EligibilityController::class, 'update'])
        ->where('user', '[1-9][0-9]{0,19}')
        ->middleware('throttle:eligibility-write')->name('eligibility.update');
});

require __DIR__.'/auth.php';
