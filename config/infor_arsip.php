<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Infor-Arsip Configuration
    |--------------------------------------------------------------------------
    |
    | Konfigurasi integrasi API, batas berkas, dan koneksi ke sistem MBKM.
    |
    */

    'mbkm' => [
        'origin' => rtrim((string) env('LINTAS_ORIGIN', env('MBKM_ORIGIN', 'http://localhost')), '/'),
        'service_token' => env('LINTAS_SERVICE_TOKEN', env('MBKM_SERVICE_TOKEN')),
        'verify_approval_path' => env('MBKM_VERIFY_APPROVAL_PATH', '/api/v1/infor-arsip/verify-approval'),
        'timeout' => (int) env('MBKM_VERIFY_TIMEOUT', 15),
        'retry_times' => (int) env('MBKM_VERIFY_RETRY', 2),
        'retry_sleep' => (int) env('MBKM_VERIFY_RETRY_SLEEP', 500),
    ],

    'max_pdf_size_kb' => (int) env('INFOR_ARSIP_MAX_PDF_SIZE_KB', 10240), // 10 MB default

    'api_rate_limit' => (int) env('INFOR_ARSIP_API_RATE_LIMIT', 60), // Requests per minute

    'phase_3_enabled' => (bool) env('INFOR_ARSIP_PHASE_3_ENABLED', true),
];
