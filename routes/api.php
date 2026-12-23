<?php

use App\Http\Controllers\RadarApiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->name('api.')->group(function () {
    Route::get('/user', fn (Request $request) => $request->user())->name('user');
    Route::get('/matches/{match}/radar', [RadarApiController::class, 'snapshot'])->name('match.radar');
});
