<?php

use App\Http\Controllers\AffiliationController;
use App\Http\Controllers\EligibilityController;
use App\Http\Controllers\MembershipController;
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

Route::middleware(['auth', 'verified'])->prefix('admin/affiliations')->group(function () {
    Route::get('/', [AffiliationController::class, 'index'])
        ->middleware('throttle:affiliation-read')->name('affiliations.index');
    Route::get('/create', [AffiliationController::class, 'create'])
        ->middleware('throttle:affiliation-read')->name('affiliations.create');
    Route::post('/', [AffiliationController::class, 'store'])
        ->middleware('throttle:affiliation-write')->name('affiliations.store');
    Route::get('/{affiliation}', [AffiliationController::class, 'show'])
        ->where('affiliation', '[1-9][0-9]{0,19}')
        ->middleware('throttle:affiliation-read')->name('affiliations.show');
    Route::post('/{affiliation}', [AffiliationController::class, 'update'])
        ->where('affiliation', '[1-9][0-9]{0,19}')
        ->middleware('throttle:affiliation-write')->name('affiliations.update');
});

Route::middleware(['auth', 'verified'])->prefix('admin/memberships')->group(function () {
    Route::get('/', [MembershipController::class, 'index'])
        ->middleware('throttle:membership-read')->name('memberships.index');
    Route::get('/create', [MembershipController::class, 'create'])
        ->middleware('throttle:membership-read')->name('memberships.create');
    Route::post('/', [MembershipController::class, 'store'])
        ->middleware('throttle:membership-write')->name('memberships.store');
    Route::get('/{membership}', [MembershipController::class, 'show'])
        ->where('membership', '[1-9][0-9]{0,19}')
        ->middleware('throttle:membership-read')->name('memberships.show');
    Route::post('/{membership}', [MembershipController::class, 'update'])
        ->where('membership', '[1-9][0-9]{0,19}')
        ->middleware('throttle:membership-write')->name('memberships.update');
});

require __DIR__.'/auth.php';
