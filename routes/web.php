<?php

use App\Http\Controllers\RadarApiController;
use App\Livewire\Academy\FlightAcademy;
use App\Livewire\Match\AirportManagement;
use App\Livewire\Match\ContractsAndDiplomacy;
use App\Livewire\Match\FinanceAndLeaderboard;
use App\Livewire\Match\FleetHub;
use App\Livewire\Match\FlightOperations;
use App\Livewire\Match\FreightCharterBoard;
use App\Livewire\Match\MatchDashboard;
use App\Livewire\Matches\MatchLobbyIndex;
use App\Livewire\Matches\MatchLobbyRoom;
use App\Livewire\Matches\SingleplayerSetup;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::view('/profile', 'profile')->name('profile');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', MatchLobbyIndex::class)->name('dashboard');

    // Lobby, Singleplayer & Matchmaking
    Route::get('/matches', MatchLobbyIndex::class)->name('matches.index');
    Route::get('/singleplayer', SingleplayerSetup::class)->name('singleplayer.setup');
    Route::get('/matches/{match}/lobby', MatchLobbyRoom::class)->name('matches.lobby');

    // Interactive Flight Academy Manual
    Route::get('/academy/{chapter?}', [FlightAcademy::class, '__invoke'])->name('academy.index');

    // Inside Active / Finished Match (Strictly Protected by EnsureMatchParticipant)
    Route::prefix('/m/{match}')->middleware(['match.participant'])->group(function () {
        Route::get('/', MatchDashboard::class)->name('match.dashboard');
        Route::get('/radar-snapshot', [RadarApiController::class, 'snapshot'])->name('match.radar.snapshot');

        // Interactive Pilot-to-ATC & Emergency Diversion Endpoints
        Route::post('/flights/{flight}/atc-request', [RadarApiController::class, 'submitAtcRequest'])->name('match.radar.atc-request');
        Route::post('/atc-requests/{atcRequest}/respond', [RadarApiController::class, 'respondAtcRequest'])->name('match.radar.atc-respond');
        Route::get('/flights/{flight}/diversion-options', [RadarApiController::class, 'diversionOptions'])->name('match.radar.diversion-options');
        Route::post('/flights/{flight}/emergency-divert', [RadarApiController::class, 'declareEmergencyDivert'])->name('match.radar.emergency-divert');
        Route::post('/airplanes/{airplane}/ferry-from-diversion', [RadarApiController::class, 'ferryFromDiversion'])->name('match.radar.ferry-from-diversion');

        Route::get('/fleet', FleetHub::class)->name('match.fleet');
        Route::get('/contracts', ContractsAndDiplomacy::class)->name('match.contracts');
        Route::get('/operations', FlightOperations::class)->name('match.operations');
        Route::get('/board', FreightCharterBoard::class)->name('match.board');
        Route::get('/airport', AirportManagement::class)->name('match.airport');
        Route::get('/finance', FinanceAndLeaderboard::class)->name('match.finance');
    });
});

require __DIR__.'/auth.php';
