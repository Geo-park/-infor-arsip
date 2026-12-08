<?php

use App\Http\Controllers\Api\DocumentIssuanceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — Infor-Arsip
|--------------------------------------------------------------------------
|
| Rute API terautentikasi untuk integrasi antar-aplikasi (Service-to-Service).
| Menegakkan protokol Bearer API Key, Idempotensi, dan Rate Limiting.
|
*/

Route::prefix('v1')->middleware(['throttle:60,1'])->group(function () {
    // IA-01: Daftarkan permintaan penerbitan surat magang
    Route::post('/documents/issue', [DocumentIssuanceController::class, 'issue'])
        ->middleware('auth.app');

    // IA-02: Rekonsiliasi status penerbitan berdasarkan Idempotency-Key
    Route::get('/documents/by-idempotency/{key}/status', [DocumentIssuanceController::class, 'statusByIdempotency'])
        ->middleware('auth.app');

    // IA-03: Unduh berkas PDF resmi final
    Route::get('/documents/{documentId}/download', [DocumentIssuanceController::class, 'downloadDocument'])
        ->middleware('auth.app');
});
