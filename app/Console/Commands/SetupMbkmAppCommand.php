<?php

namespace App\Console\Commands;

use App\Services\IntegratedApplicationService;
use Illuminate\Console\Command;
use Throwable;

class SetupMbkmAppCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'infor-arsip:setup-mbkm
                            {--api-key= : Service Bearer token dari MBKM}
                            {--webhook-secret= : Shared secret HMAC-SHA256 untuk webhook}
                            {--webhook-url= : Target URL webhook MBKM}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Provision atau perbarui kredensial aplikasi terintegrasi MBKM Fakultas';

    /**
     * Execute the console command.
     */
    public function handle(IntegratedApplicationService $appService): int
    {
        $apiKey = $this->option('api-key') ?: $this->secret('Masukkan MBKM API Key');
        $webhookSecret = $this->option('webhook-secret') ?: $this->secret('Masukkan Webhook Shared Secret');
        $webhookUrl = $this->option('webhook-url') ?: $this->ask('Masukkan Webhook URL MBKM (opsional)');

        if (empty($apiKey) || empty($webhookSecret)) {
            $this->error('API Key dan Webhook Secret wajib diisi.');
            return self::INVALID;
        }

        try {
            $app = $appService->provisionMbkm($apiKey, $webhookSecret, $webhookUrl);
            $this->info("Kredensial MBKM berhasil disimpan. Code: {$app->code}, ID: {$app->id}");
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Gagal menyimpan kredensial MBKM: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
