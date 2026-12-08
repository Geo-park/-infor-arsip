<?php

use App\Http\Controllers\PublicVerificationController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'service' => config('app.name', 'Infor-Arsip'),
        'status' => 'operational',
        'api_version' => 'v1',
    ]);
});

// PUB-01: Verifikasi publik QR Code token
Route::get('/v/{token}', [PublicVerificationController::class, 'verify'])
    ->middleware(['throttle:30,1'])
    ->name('public.verify');
