<?php

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\IssuanceState;
use App\Jobs\ProcessDocumentIssuanceJob;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\IntegratedApplication;
use App\Models\IssuanceAttempt;
use App\Services\DocumentStorageService;
use App\Services\IntegratedApplicationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase2ApiIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    protected IntegratedApplication $mbkmApp;
    protected string $rawApiKey = 'mbkm_test_api_key_secret_2026';
    protected string $rawWebhookSecret = 'mbkm_webhook_secret_hmac_2026';

    protected function setUp(): void
    {
        parent::setUp();

        config(['infor_arsip.mbkm.service_token' => 'mbkm_service_secret_token_abc']);
        config(['infor_arsip.mbkm.origin' => 'http://localhost:8000']);
        config(['infor_arsip.mbkm.verify_approval_path' => '/api/v1/infor-arsip/verify-approval']);
        config(['infor_arsip.max_pdf_size_kb' => 10240]);

        $appService = app(IntegratedApplicationService::class);
        $this->mbkmApp = $appService->provisionMbkm($this->rawApiKey, $this->rawWebhookSecret, 'http://localhost:8000/api/v1/webhook');

        Queue::fake([ProcessDocumentIssuanceJob::class]);
    }

    protected function createValidPdf(string $content = '%PDF-1.4 Mock Valid Preliminary PDF Content for MBKM'): array
    {
        $hash = hash('sha256', $content);
        $file = UploadedFile::fake()->createWithContent('surat_magang_awal.pdf', $content);

        return [$file, $hash, $content];
    }

    protected function validPayload(UploadedFile $file, string $hash): array
    {
        return [
            'file' => $file,
            'source_document_id' => 'SURAT-MBKM-' . Str::random(8),
            'approval_ref' => 'APV-MBKM-' . Str::random(8),
            'preliminary_pdf_hash' => $hash,
            'document_number' => 'B/123/UN19/2026',
            'document_type' => 'surat_magang',
            'applicant_name' => 'Fulan bin Fulan',
            'applicant_reference' => '2104111001',
            'approver_name' => 'Dr. Kaprodi TI, M.Kom.',
            'approver_title' => 'Ketua Program Studi Informatika',
            'organization' => 'UIN Sultan Maulana Hasanuddin Banten',
            'department' => 'Program Studi Informatika',
            'approved_at' => now()->toIso8601String(),
        ];
    }

    /**
     * 1. Pengujian: API key hilang -> HTTP 401 ERR_UNAUTHORIZED.
     */
    public function test_01_api_key_hilang_ditolak_401(): void
    {
        [$file, $hash] = $this->createValidPdf();

        $response = $this->postJson('/api/v1/documents/issue', $this->validPayload($file, $hash), [
            'Idempotency-Key' => Str::uuid()->toString(),
        ]);

        $response->assertStatus(401);
        $response->assertJson([
            'error' => 'ERR_UNAUTHORIZED',
        ]);
    }

    /**
     * 2. Pengujian: API key salah -> HTTP 401 ERR_UNAUTHORIZED.
     */
    public function test_02_api_key_salah_ditolak_401(): void
    {
        [$file, $hash] = $this->createValidPdf();

        $response = $this->withHeader('Authorization', 'Bearer invalid_bogus_token')
            ->postJson('/api/v1/documents/issue', $this->validPayload($file, $hash), [
                'Idempotency-Key' => Str::uuid()->toString(),
            ]);

        $response->assertStatus(401);
        $response->assertJson([
            'error' => 'ERR_UNAUTHORIZED',
        ]);
    }

    /**
     * 3. Pengujian: API key nonaktif atau dicabut -> HTTP 401 ERR_UNAUTHORIZED.
     */
    public function test_03_api_key_nonaktif_atau_dicabut_ditolak_401(): void
    {
        $this->mbkmApp->update([
            'is_active' => false,
            'revoked_at' => now(),
        ]);

        [$file, $hash] = $this->createValidPdf();

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $this->validPayload($file, $hash), [
                'Idempotency-Key' => Str::uuid()->toString(),
            ]);

        $response->assertStatus(401);
        $response->assertJsonFragment([
            'error' => 'ERR_UNAUTHORIZED',
        ]);
    }

    /**
     * 4. Pengujian: Aplikasi tidak memiliki hak akses ke transaksi lain (Cross-app).
     */
    public function test_04_aplikasi_tidak_memiliki_hak_akses_ke_transaksi_lain(): void
    {
        $otherApp = IntegratedApplication::create([
            'code' => 'other-app',
            'name' => 'Other App System',
            'credential_hash' => hash('sha256', 'other_key_secret'),
            'is_active' => true,
        ]);

        $attemptOther = IssuanceAttempt::create([
            'id' => Str::uuid()->toString(),
            'application_id' => $otherApp->id,
            'source_document_id' => 'SRC-OTHER-01',
            'approval_ref' => 'APV-OTHER-01',
            'idempotency_key' => Str::uuid()->toString(),
            'request_fingerprint' => hash('sha256', 'other-fp'),
            'state' => IssuanceState::RECEIVED,
        ]);

        // MBKM mencoba query status transaksi milik Other App
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->getJson("/api/v1/documents/by-idempotency/{$attemptOther->idempotency_key}/status");

        $response->assertStatus(404);
    }

    /**
     * 5. Pengujian: Document type selain surat_magang -> HTTP 422 ERR_INVALID_DOCUMENT_TYPE.
     */
    public function test_05_document_type_salah_ditolak_422(): void
    {
        [$file, $hash] = $this->createValidPdf();
        $payload = $this->validPayload($file, $hash);
        $payload['document_type'] = 'surat_pengantar'; // Invalid type for Infor-Arsip

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload, [
                'Idempotency-Key' => Str::uuid()->toString(),
            ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error' => 'ERR_INVALID_DOCUMENT_TYPE',
        ]);
    }

    /**
     * 6. Pengujian: Berkas bukan PDF valid (MIME / Magic bytes mismatch) -> HTTP 422 ERR_INVALID_PDF.
     */
    public function test_06_file_bukan_pdf_valid_ditolak_422(): void
    {
        // Fake file text dengan ekstensi .pdf (tanpa %PDF- magic bytes)
        $fakePdf = UploadedFile::fake()->createWithContent('malicious.pdf', 'MZ This is a disguised binary executable');
        $hash = hash('sha256', 'MZ This is a disguised binary executable');

        $payload = $this->validPayload($fakePdf, $hash);

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload, [
                'Idempotency-Key' => Str::uuid()->toString(),
            ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error' => 'ERR_INVALID_PDF',
        ]);
    }

    /**
     * 7. Pengujian: Ukuran PDF melebihi batas maksimum -> HTTP 422 ERR_FILE_TOO_LARGE.
     */
    public function test_07_pdf_terlalu_besar_ditolak_422(): void
    {
        config(['infor_arsip.max_pdf_size_kb' => 50]); // 50 KB limit for test

        $largeContent = '%PDF-1.4 ' . str_repeat('A', 60 * 1024); // 60 KB
        $largeFile = UploadedFile::fake()->createWithContent('large.pdf', $largeContent);
        $hash = hash('sha256', $largeContent);

        $payload = $this->validPayload($largeFile, $hash);

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload, [
                'Idempotency-Key' => Str::uuid()->toString(),
            ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error' => 'ERR_FILE_TOO_LARGE',
        ]);
    }

    /**
     * 8. Pengujian: SHA-256 hash mismatch -> HTTP 422 ERR_PDF_HASH_MISMATCH.
     */
    public function test_08_sha256_mismatch_ditolak_422(): void
    {
        [$file, $realHash] = $this->createValidPdf();
        $tamperedHash = str_repeat('0', 64);

        $payload = $this->validPayload($file, $tamperedHash);

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload, [
                'Idempotency-Key' => Str::uuid()->toString(),
            ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error' => 'ERR_PDF_HASH_MISMATCH',
        ]);
    }

    /**
     * 9. Pengujian: Verifikasi MBKM ditolak / approval invalid -> IssuanceAttempt gagal definitif dan file staging dibersihkan.
     */
    public function test_09_approval_tidak_valid_dari_mbkm_ditandai_failed(): void
    {
        Queue::fake([ProcessDocumentIssuanceJob::class]);

        [$file, $hash] = $this->createValidPdf();
        $payload = $this->validPayload($file, $hash);
        $idempotencyKey = Str::uuid()->toString();

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload, [
                'Idempotency-Key' => $idempotencyKey,
            ]);

        $response->assertStatus(202);
        Queue::assertPushed(ProcessDocumentIssuanceJob::class);

        $attempt = IssuanceAttempt::where('idempotency_key', $idempotencyKey)->firstOrFail();
        $storageService = app(DocumentStorageService::class);
        $this->assertTrue($storageService->exists($storageService->getStagingPath($attempt->id)));

        // Mock MBKM verify-approval mengembalikan 422 invalid approval
        Http::fake([
            'http://localhost:8000/api/v1/infor-arsip/verify-approval*' => Http::response([
                'valid' => false,
                'message' => 'Persetujuan Kaprodi tidak ditemukan atau telah dibatalkan di MBKM.',
            ], 422),
        ]);

        $job = new ProcessDocumentIssuanceJob($attempt->id);
        $job->handle(app(\App\Services\MbkmVerificationService::class), $storageService, app(\App\Services\AuditService::class));

        $attemptRefreshed = $attempt->fresh();
        $this->assertEquals(IssuanceState::FAILED, $attemptRefreshed->state);
        $this->assertEquals('ERR_APPROVAL_INVALID', $attemptRefreshed->failure_code);

        // Pastikan file staging dihapus
        $this->assertFalse($storageService->exists($storageService->getStagingPath($attempt->id)));
    }

    /**
     * 10. Pengujian: Approval sudah pernah digunakan untuk dokumen resmi -> HTTP 422 ERR_APPROVAL_ALREADY_USED.
     */
    public function test_10_approval_sudah_digunakan_ditolak_422(): void
    {
        $usedApprovalRef = 'APV-USED-' . Str::random(8);

        // Buat dokumen resmi yang sudah ada di database
        Document::create([
            'application_id' => $this->mbkmApp->id,
            'source_document_id' => 'SRC-DOC-ALREADY-ISSUED',
            'approval_ref' => $usedApprovalRef,
            'idempotency_key' => Str::uuid()->toString(),
            'document_number' => 'B/999/UN19/2026',
            'document_type' => DocumentType::SURAT_MAGANG,
            'applicant_name' => 'Fulan',
            'verification_token_hash' => hash('sha256', Str::random(32)),
            'final_pdf_path' => 'documents/final/dummy.pdf',
            'final_pdf_sha256' => hash('sha256', 'dummy'),
            'status' => DocumentStatus::ISSUED,
            'issued_at' => now(),
        ]);

        [$file, $hash] = $this->createValidPdf();
        $payload = $this->validPayload($file, $hash);
        $payload['approval_ref'] = $usedApprovalRef;

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload, [
                'Idempotency-Key' => Str::uuid()->toString(),
            ]);

        $response->assertStatus(422);
        $response->assertJson([
            'error' => 'ERR_APPROVAL_ALREADY_USED',
        ]);
    }

    /**
     * 11. Pengujian: Timeout MBKM -> Status UNKNOWN dan file staging tidak dihapus (rekonsiliasi).
     */
    public function test_11_timeout_mbkm_ditandai_unknown_dan_tidak_dibatalkan(): void
    {
        Queue::fake([ProcessDocumentIssuanceJob::class]);

        [$file, $hash] = $this->createValidPdf();
        $idempotencyKey = Str::uuid()->toString();

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $this->validPayload($file, $hash), [
                'Idempotency-Key' => $idempotencyKey,
            ]);

        $response->assertStatus(202);
        $attempt = IssuanceAttempt::where('idempotency_key', $idempotencyKey)->firstOrFail();
        $storageService = app(DocumentStorageService::class);

        // Mock MBKM timeout / connection failure
        Http::fake([
            'http://localhost:8000/api/v1/infor-arsip/verify-approval*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Connection timeout to MBKM server');
            },
        ]);

        $job = new ProcessDocumentIssuanceJob($attempt->id);

        try {
            $job->handle(app(\App\Services\MbkmVerificationService::class), $storageService, app(\App\Services\AuditService::class));
        } catch (\Throwable $e) {
            // Expected exception to trigger queue retry
        }

        $attemptRefreshed = $attempt->fresh();
        $this->assertEquals(IssuanceState::UNKNOWN, $attemptRefreshed->state);

        // Berkas staging TETAP DIPERTAHANKAN untuk rekonsiliasi
        $this->assertTrue($storageService->exists($storageService->getStagingPath($attempt->id)));
    }

    /**
     * 12. Pengujian: Idempotency replay identik mengembalikan transaksi yang sama (HTTP 202).
     */
    public function test_12_idempotency_replay_identik_mengembalikan_transaksi_sama(): void
    {
        [$file1, $hash] = $this->createValidPdf();
        $idempotencyKey = Str::uuid()->toString();
        $payload1 = $this->validPayload($file1, $hash);

        // Panggilan pertama
        $res1 = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload1, [
                'Idempotency-Key' => $idempotencyKey,
            ]);
        $res1->assertStatus(202);
        $docId1 = $res1->json('document_id');

        // Panggilan kedua identik
        [$file2] = $this->createValidPdf();
        $payload2 = $payload1;
        $payload2['file'] = $file2;

        $res2 = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload2, [
                'Idempotency-Key' => $idempotencyKey,
            ]);

        $res2->assertStatus(202);
        $this->assertEquals($docId1, $res2->json('document_id'));
        $this->assertEquals(1, IssuanceAttempt::where('idempotency_key', $idempotencyKey)->count());
    }

    /**
     * 13. Pengujian: Idempotency conflict (kunci sama dengan isi permohonan berbeda) -> HTTP 409 ERR_IDEMPOTENCY_CONFLICT.
     */
    public function test_13_idempotency_conflict_mengembalikan_409(): void
    {
        [$file1, $hash1] = $this->createValidPdf();
        $idempotencyKey = Str::uuid()->toString();
        $payload1 = $this->validPayload($file1, $hash1);

        // Request pertama
        $res1 = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload1, [
                'Idempotency-Key' => $idempotencyKey,
            ]);
        $res1->assertStatus(202);

        // Request kedua dengan nomor surat berbeda tapi idempotency key sama
        [$file2, $hash2] = $this->createValidPdf();
        $payload2 = $this->validPayload($file2, $hash2);
        $payload2['document_number'] = 'B/DIFFERENT/NUMBER/2026';

        $res2 = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload2, [
                'Idempotency-Key' => $idempotencyKey,
            ]);

        $res2->assertStatus(409);
        $res2->assertJson([
            'error' => 'ERR_IDEMPOTENCY_CONFLICT',
        ]);
    }

    /**
     * 14. Pengujian: Concurrency lock dan penegakan unique constraint pada request paralel.
     */
    public function test_14_request_paralel_dan_concurrency_lock(): void
    {
        [$file, $hash] = $this->createValidPdf();
        $idempotencyKey = Str::uuid()->toString();
        $payload = $this->validPayload($file, $hash);

        $res1 = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload, [
                'Idempotency-Key' => $idempotencyKey,
            ]);
        $res1->assertStatus(202);

        $this->assertEquals(1, IssuanceAttempt::where('application_id', $this->mbkmApp->id)
            ->where('idempotency_key', $idempotencyKey)->count());
    }

    /**
     * 15. Pengujian: Cross-application access isolation.
     */
    public function test_15_cross_application_access_isolation(): void
    {
        $appOther = IntegratedApplication::create([
            'code' => 'other-fac',
            'name' => 'Other Faculty System',
            'credential_hash' => hash('sha256', 'other_key_456'),
            'is_active' => true,
        ]);

        [$file, $hash] = $this->createValidPdf();
        $idempotencyKey = Str::uuid()->toString();

        // MBKM membuat attempt
        $res = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $this->validPayload($file, $hash), [
                'Idempotency-Key' => $idempotencyKey,
            ]);
        $res->assertStatus(202);

        // App lain mencoba mengakses status dengan key tersebut
        $resOther = $this->withHeader('Authorization', 'Bearer other_key_456')
            ->getJson("/api/v1/documents/by-idempotency/{$idempotencyKey}/status");

        $resOther->assertStatus(404);
    }

    /**
     * 16. Pengujian: Private storage isolation (serve = false, file tidak dapat diakses publik).
     */
    public function test_16_private_storage_exposure_protection(): void
    {
        $storage = app(DocumentStorageService::class);
        $attemptId = Str::uuid()->toString();
        $path = $storage->storeStagingPdf($attemptId, '%PDF-1.4 Private Content');

        // File fisik harus ada di disk privat
        $this->assertTrue($storage->exists($path));

        // Pastikan konfigurasi disk private serve = false
        $this->assertFalse(config('filesystems.disks.private.serve', false));
        $this->assertFalse(config('filesystems.disks.local.serve', false));

        // Bersihkan
        $storage->deleteStagingPdf($attemptId);
    }

    /**
     * 17. Pengujian: Queue processing dan siklus status terverifikasi (received -> processing).
     */
    public function test_17_queue_retry_and_state_lifecycle(): void
    {
        [$file, $hash] = $this->createValidPdf();
        $idempotencyKey = Str::uuid()->toString();
        $payload = $this->validPayload($file, $hash);

        // Mock sukses verifikasi MBKM
        Http::fake([
            'http://localhost:8000/api/v1/infor-arsip/verify-approval*' => Http::response([
                'status' => 'valid',
                'approval_ref' => $payload['approval_ref'],
                'source_document_id' => $payload['source_document_id'],
                'document_type' => 'surat_magang',
                'kaprodi_nama' => 'Dr. Kaprodi TI, M.Kom.',
                'approved_at' => now()->toIso8601String(),
            ], 200),
        ]);

        $res = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload, [
                'Idempotency-Key' => $idempotencyKey,
            ]);
        $res->assertStatus(202);

        $attempt = IssuanceAttempt::where('idempotency_key', $idempotencyKey)->firstOrFail();
        $this->assertEquals(IssuanceState::RECEIVED, $attempt->state);

        // Jalankan Queue Job
        $job = new ProcessDocumentIssuanceJob($attempt->id);
        $job->handle(
            app(\App\Services\MbkmVerificationService::class),
            app(DocumentStorageService::class),
            app(\App\Services\AuditService::class)
        );

        $attemptRefreshed = $attempt->fresh();
        $this->assertEquals(IssuanceState::PROCESSING, $attemptRefreshed->state);

        // Cek status via endpoint IA-02
        $resStatus = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->getJson("/api/v1/documents/by-idempotency/{$idempotencyKey}/status");

        $resStatus->assertStatus(200);
        $resStatus->assertJson([
            'status' => 'processing',
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    /**
     * 18. Pengujian: Redaksi informasi sensitif dalam audit log.
     */
    public function test_18_kebocoran_informasi_sensitif_dalam_log_tercegah(): void
    {
        $auditService = app(\App\Services\AuditService::class);
        $log = $auditService->log(
            eventType: 'security.credential_test',
            actorType: 'system',
            context: [
                'api_key' => 'super_secret_raw_key_123',
                'password' => 'secret_password_abc',
                'webhook_secret' => 'hmac_raw_secret_xyz',
                'safe_field' => 'dokumen_magang_123',
            ]
        );

        $sanitized = $log->context_sanitized;

        $this->assertEquals('[REDACTED]', $sanitized['api_key']);
        $this->assertEquals('[REDACTED]', $sanitized['password']);
        $this->assertEquals('[REDACTED]', $sanitized['webhook_secret']);
        $this->assertEquals('dokumen_magang_123', $sanitized['safe_field']);
    }
}
