<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\SignalController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);
Route::get('/signal', SignalController::class);
