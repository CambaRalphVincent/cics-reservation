<?php

use App\Http\Controllers\AffiliationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EligibilityController;
use App\Http\Controllers\EquipmentDecisionController;
use App\Http\Controllers\EquipmentLoanResolutionController;
use App\Http\Controllers\EquipmentMissingController;
use App\Http\Controllers\EquipmentOverdueController;
use App\Http\Controllers\EquipmentReceiptCorrectionController;
use App\Http\Controllers\EquipmentReleaseController;
use App\Http\Controllers\EquipmentReservationController;
use App\Http\Controllers\EquipmentReturnController;
use App\Http\Controllers\EquipmentShelfCountController;
use App\Http\Controllers\EquipmentShortageController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RoomCatalogController;
use App\Http\Controllers\RoomDecisionController;
use App\Http\Controllers\RoomReservationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request) {
    $catalogCounts = ['room' => 0, 'equipment' => 0];
    if ($request->user() !== null) {
        $counts = DB::table('resources')->whereNull('retired_at')
            ->whereIn('kind', array_keys($catalogCounts))
            ->selectRaw('kind, COUNT(*) AS total')->groupBy('kind')->get();

        foreach ($counts as $row) {
            $catalogCounts[$row->kind] = (int) $row->total;
        }
    }

    return view('welcome', ['catalogCounts' => $catalogCounts]);
});

Route::get('/dashboard', DashboardController::class)->middleware(['auth', 'verified'])->name('dashboard');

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

Route::middleware(['auth', 'verified'])->prefix('admin/rooms')->group(function () {
    Route::get('/', [RoomCatalogController::class, 'index'])->middleware('throttle:room-read')->name('rooms.index');
    Route::get('/create', [RoomCatalogController::class, 'create'])->middleware('throttle:room-read')->name('rooms.create');
    Route::post('/', [RoomCatalogController::class, 'store'])->middleware('throttle:room-write')->name('rooms.store');
    Route::get('/{room}', [RoomCatalogController::class, 'show'])->where('room', '[1-9][0-9]{0,19}')
        ->middleware('throttle:room-read')->name('rooms.show');
    Route::post('/{room}', [RoomCatalogController::class, 'update'])->where('room', '[1-9][0-9]{0,19}')
        ->middleware('throttle:room-write')->name('rooms.update');
});

Route::middleware('auth')->group(function () {
    Route::get('/availability/rooms', [RoomReservationController::class, 'availability'])
        ->middleware('throttle:availability-read')->name('availability.rooms');
    Route::get('/availability/equipment', [EquipmentReservationController::class, 'availability'])
        ->middleware('throttle:availability-read')->name('availability.equipment');
    Route::match(['get', 'post'], '/reservations/equipment/create', [EquipmentReservationController::class, 'create'])
        ->middleware(['verified', 'throttle:reservation-read'])->name('equipment-reservations.create');
    Route::post('/reservations/equipment/preview', [EquipmentReservationController::class, 'preview'])
        ->middleware(['verified', 'throttle:reservation-write'])->name('equipment-reservations.preview');
    Route::post('/reservations/equipment', [EquipmentReservationController::class, 'store'])
        ->middleware(['verified', 'throttle:reservation-write'])->name('equipment-reservations.store');
    Route::get('/reservations', [RoomReservationController::class, 'index'])
        ->middleware('throttle:reservation-read')->name('reservations.index');
    Route::match(['get', 'post'], '/reservations/create', [RoomReservationController::class, 'create'])
        ->middleware(['verified', 'throttle:reservation-read'])->name('reservations.create');
    Route::get('/reservations/preview', static fn () => to_route('reservations.create'))
        ->middleware(['verified', 'throttle:reservation-read']);
    Route::post('/reservations/preview', [RoomReservationController::class, 'preview'])
        ->middleware(['verified', 'throttle:reservation-write'])->name('reservations.preview');
    Route::post('/reservations', [RoomReservationController::class, 'store'])
        ->middleware(['verified', 'throttle:reservation-write'])->name('reservations.store');
    Route::get('/reservations/{reservation}', [RoomReservationController::class, 'show'])
        ->where('reservation', '[1-9][0-9]{0,19}')->middleware('throttle:reservation-read')->name('reservations.show');
    Route::get('/reservations/{reservation}/letter', [RoomReservationController::class, 'letter'])
        ->where('reservation', '[1-9][0-9]{0,19}')->middleware('throttle:reservation-read')->name('reservations.letter');
    Route::post('/reservations/{reservation}/letter/qr', [RoomReservationController::class, 'issueLetterQr'])
        ->where('reservation', '[1-9][0-9]{0,19}')->middleware(['verified', 'throttle:reservation-write'])->name('reservations.letter-qr');
    Route::get('/reservations/{reservation}/cancel', [RoomReservationController::class, 'cancelPreview'])
        ->where('reservation', '[1-9][0-9]{0,19}')->middleware('throttle:reservation-read')->name('reservations.cancel-preview');
    Route::post('/reservations/{reservation}/cancel', [RoomReservationController::class, 'cancel'])
        ->where('reservation', '[1-9][0-9]{0,19}')->middleware('throttle:reservation-write')->name('reservations.cancel');
});

Route::middleware(['auth', 'verified'])->prefix('staff/room-decisions')->name('staff.room-decisions.')->group(function () {
    Route::get('/', [RoomDecisionController::class, 'index'])->middleware('throttle:room-decision-read')->name('index');
    Route::get('/{reservation}', [RoomDecisionController::class, 'show'])->where('reservation', '[1-9][0-9]{0,19}')
        ->middleware('throttle:room-decision-read')->name('show');
    Route::post('/{reservation}', [RoomDecisionController::class, 'update'])->where('reservation', '[1-9][0-9]{0,19}')
        ->middleware('throttle:room-decision-write')->name('update');
});

Route::middleware(['auth', 'verified'])->prefix('staff/equipment-decisions')->name('staff.equipment-decisions.')->group(function () {
    Route::get('/', [EquipmentDecisionController::class, 'index'])->middleware('throttle:room-decision-read')->name('index');
    Route::get('/{reservation}', [EquipmentDecisionController::class, 'show'])->where('reservation', '[1-9][0-9]{0,19}')
        ->middleware('throttle:room-decision-read')->name('show');
    Route::post('/{reservation}', [EquipmentDecisionController::class, 'update'])->where('reservation', '[1-9][0-9]{0,19}')
        ->middleware('throttle:room-decision-write')->name('update');
});

Route::middleware(['auth', 'verified'])->prefix('staff/equipment-releases')->name('staff.equipment-releases.')->group(function () {
    Route::get('/', [EquipmentReleaseController::class, 'index'])->middleware('throttle:equipment-release-read')->name('index');
    Route::post('/scan', [EquipmentReleaseController::class, 'index'])->middleware('throttle:equipment-release-read')->name('scan');
    Route::get('/{occurrence}', [EquipmentReleaseController::class, 'show'])->where('occurrence', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-release-read')->name('show');
    Route::post('/{occurrence}', [EquipmentReleaseController::class, 'store'])->where('occurrence', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-release-write')->name('store');
});

Route::middleware(['auth', 'verified'])->prefix('staff/equipment-shelf-counts')->name('staff.equipment-shelf-counts.')->group(function () {
    Route::get('/', [EquipmentShelfCountController::class, 'index'])->middleware('throttle:equipment-return-read')->name('index');
    Route::get('/{pool}', [EquipmentShelfCountController::class, 'show'])->where('pool', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-return-read')->name('show');
    Route::post('/{pool}/preview', [EquipmentShelfCountController::class, 'preview'])->where('pool', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-return-read')->name('preview');
    Route::post('/{pool}', [EquipmentShelfCountController::class, 'store'])->where('pool', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-return-write')->name('store');
});

Route::get('staff/equipment-shortages', EquipmentShortageController::class)
    ->middleware(['auth', 'verified', 'throttle:equipment-return-read'])->name('staff.equipment-shortages.index');

Route::get('staff/equipment-overdue', EquipmentOverdueController::class)
    ->middleware(['auth', 'verified', 'throttle:equipment-return-read'])->name('staff.equipment-overdue.index');

Route::middleware(['auth', 'verified'])->prefix('staff/equipment-no-shows')->name('staff.equipment-no-shows.')->group(function () {
    Route::get('/', [EquipmentReleaseController::class, 'index'])->middleware('throttle:equipment-release-read')->name('index');
    Route::get('/{occurrence}', [EquipmentReleaseController::class, 'show'])->where('occurrence', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-release-read')->name('show');
    Route::post('/{occurrence}', [EquipmentReleaseController::class, 'store'])->where('occurrence', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-release-write')->name('store');
});

Route::middleware(['auth', 'verified'])->prefix('staff/equipment-returns')->name('staff.equipment-returns.')->group(function () {
    Route::get('/', [EquipmentReturnController::class, 'index'])->middleware('throttle:equipment-return-read')->name('index');
    Route::post('/scan', [EquipmentReturnController::class, 'index'])->middleware('throttle:equipment-return-read')->name('scan');
    Route::get('/{occurrence}', [EquipmentReturnController::class, 'show'])->where('occurrence', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-return-read')->name('show');
    Route::post('/{occurrence}/preview', [EquipmentReturnController::class, 'preview'])->where('occurrence', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-return-read')->name('preview');
    Route::post('/{occurrence}', [EquipmentReturnController::class, 'store'])->where('occurrence', '[1-9][0-9]{0,19}')
        ->middleware('throttle:equipment-return-write')->name('store');
});

foreach ([
    'equipment-receipt-corrections' => EquipmentReceiptCorrectionController::class,
    'equipment-repairs' => EquipmentLoanResolutionController::class,
    'equipment-closures' => EquipmentLoanResolutionController::class,
    'equipment-missing' => EquipmentMissingController::class,
    'equipment-recoveries' => EquipmentMissingController::class,
] as $workflow => $controller) {
    Route::middleware(['auth', 'verified'])->prefix('staff/'.$workflow)->name('staff.'.$workflow.'.')->group(function () use ($controller) {
        Route::get('/', [$controller, 'index'])->middleware('throttle:equipment-return-read')->name('index');
        Route::get('/{occurrence}', [$controller, 'show'])->where('occurrence', '[1-9][0-9]{0,19}')
            ->middleware('throttle:equipment-return-read')->name('show');
        Route::post('/{occurrence}/preview', [$controller, 'preview'])->where('occurrence', '[1-9][0-9]{0,19}')
            ->middleware('throttle:equipment-return-read')->name('preview');
        Route::post('/{occurrence}', [$controller, 'store'])->where('occurrence', '[1-9][0-9]{0,19}')
            ->middleware('throttle:equipment-return-write')->name('store');
    });
}

require __DIR__.'/auth.php';
