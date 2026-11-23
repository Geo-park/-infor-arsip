<?php

namespace App\Console\Commands;

use App\Services\AdminService;
use Illuminate\Console\Command;
use Throwable;

class ProvisionAdminCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'infor-arsip:provision-admin
                            {--name= : Nama lengkap Admin}
                            {--email= : Alamat email resmi Admin}
                            {--password= : Kata sandi Admin}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Provision akun tunggal Administrator Infor-Arsip';

    /**
     * Execute the console command.
     */
    public function handle(AdminService $adminService): int
    {
        if ($adminService->hasAdmin()) {
            $this->error('Sistem Infor-Arsip telah memiliki akun Admin. Pembuatan akun kedua dilarang.');
            return self::FAILURE;
        }

        $name = $this->option('name') ?: $this->ask('Masukkan Nama Lengkap Administrator');
        $email = $this->option('email') ?: $this->ask('Masukkan Email Administrator');
        $password = $this->option('password') ?: $this->secret('Masukkan Password Administrator (min. 8 karakter)');

        if (empty($name) || empty($email) || empty($password)) {
            $this->error('Nama, email, dan password wajib diisi.');
            return self::INVALID;
        }

        try {
            $admin = $adminService->provisionAdmin($name, $email, $password);
            $this->info("Akun Admin berhasil dibuat: {$admin->name} ({$admin->email}) [ID: {$admin->id}]");
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Gagal membuat akun Admin: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
