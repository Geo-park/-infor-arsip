<?php

namespace Database\Seeders;

use App\Models\IntegratedApplication;
use Illuminate\Database\Seeder;

class IntegratedApplicationSeeder extends Seeder
{
    public function run(): void
    {
        IntegratedApplication::updateOrCreate(
            ['code' => 'mbkm_fakultas'],
            [
                'name' => 'LINTAS (MBKM Fakultas)',
                'credential_hash' => hash('sha256', 'ia_live_mbkm_fakultas_prod_key_2026'),
                'webhook_secret' => 'mbkm_webhook_secret_hmac_2026',
                'webhook_url' => 'http://localhost/mbkm_fakultas/public/api/v1/infor-arsip/webhook/document-published',
                'is_active' => true,
                'revoked_at' => null,
            ]
        );
    }
}
