<?php

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\IssuanceState;
use App\Jobs\ProcessDocumentIssuanceJob;
use App\Models\Document;
use App\Models\IntegratedApplication;
use App\Models\IssuanceAttempt;
use App\Services\AuditService;
use App\Services\DocumentStorageService;
use App\Services\MbkmVerificationService;
use App\Services\PdfStampingService;
use App\Services\QrGeneratorService;
use App\Services\WebhookDispatcherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase3IssuanceTest extends TestCase
{
    use RefreshDatabase;

    protected IntegratedApplication $appClient;
    protected string $rawApiKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rawApiKey = 'ia_live_test_phase3_key_1234567890';
        $this->appClient = IntegratedApplication::create([
            'code' => 'mbkm_test_phase3',
            'name' => 'LINTAS MBKM Testing Client',
            'credential_hash' => hash('sha256', $this->rawApiKey),
            'webhook_secret' => 'phase3_test_webhook_secret',
            'webhook_url' => 'http://localhost/mbkm_fakultas/public/api/v1/infor-arsip/webhook/document-published',
            'is_active' => true,
            'revoked_at' => null,
        ]);

        Config::set('infor_arsip.phase_3_enabled', true);
    }

    protected function createValidPdf(): array
    {
        // Minimal valid single-page PDF binary
        $content = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/MediaBox[0 0 595 842]/Parent 2 0 R>>endobj\nxref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000102 00000 n \ntrailer<</Size 4/Root 1 0 R>>\nstartxref\n178\n%%EOF";
        $tmp = tempnam(sys_get_temp_dir(), 'test_pdf_');
        file_put_contents($tmp, $content);
        $hash = hash_file('sha256', $tmp);
        $file = new UploadedFile($tmp, 'surat_magang.pdf', 'application/pdf', null, true);

        return [$file, $hash];
    }

    /**
     * 01. Uji Generator QR Code menghasilkan binary PNG valid.
     */
    public function test_01_qr_token_and_png_generation(): void
    {
        $qrService = app(QrGeneratorService::class);
        $png = $qrService->renderPng('https://infor-arsip.univ.ac.id/v/test_token_123');

        $this->assertNotEmpty($png);
        // Validasi header PNG magic bytes: \x89PNG\r\n\x1a\n
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
    }

    /**
     * 02. Uji Stamping PDF: FPDI menempelkan QR code ke halaman akhir berkas PDF.
     */
    public function test_02_pdf_stamping_with_qr_code(): void
    {
        [$file] = $this->createValidPdf();
        $qrService = app(QrGeneratorService::class);
        $png = $qrService->renderPng('https://infor-arsip.univ.ac.id/v/test_token_123');

        $stamper = app(PdfStampingService::class);
        $stampedBinary = $stamper->stampQr($file->getRealPath(), $png);

        $this->assertNotEmpty($stampedBinary);
        $this->assertStringStartsWith('%PDF-', $stampedBinary);
    }

    /**
     * 03. Uji Alur Penuh Fase 3: dari IA-01, verifikasi MBKM, stempel QR, penyimpanan dokumen resmi, dan webhook.
     */
    public function test_03_full_phase_3_lifecycle_from_issue_to_issued(): void
    {
        Queue::fake([ProcessDocumentIssuanceJob::class]);

        [$file, $hash] = $this->createValidPdf();
        $idempotencyKey = Str::uuid()->toString();

        $payload = [
            'file' => $file,
            'source_document_id' => 'SURAT-MBKM-2026-999',
            'approval_ref' => 'SK-KAPRODI-IF-2026-999',
            'preliminary_pdf_hash' => $hash,
            'document_number' => '4001/Un.17/F.IV.J.3/PP.001/XI/2026',
            'document_type' => 'surat_magang',
            'applicant_name' => 'Ahmad Fulan',
            'applicant_reference' => '2101123456',
            'approver_name' => 'Dr. Kaprodi, M.Kom.',
            'approver_title' => 'Koordinator Program Studi',
            'organization' => 'Fakultas Sains dan Teknologi',
            'department' => 'Teknik Informatika',
            'approved_at' => now()->toIso8601String(),
        ];

        // 1. Submit ke endpoint IA-01
        $res = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->postJson('/api/v1/documents/issue', $payload, [
                'Idempotency-Key' => $idempotencyKey,
            ]);

        $res->assertStatus(202);
        $attempt = IssuanceAttempt::where('idempotency_key', $idempotencyKey)->firstOrFail();
        $this->assertEquals(IssuanceState::RECEIVED, $attempt->state);

        // 2. Mock verifikasi backend MBKM & webhook listener MBKM
        Http::fake([
            'http://localhost:8000/api/v1/infor-arsip/verify-approval*' => Http::response([
                'status' => 'valid',
                'approval_ref' => $payload['approval_ref'],
                'source_document_id' => $payload['source_document_id'],
                'document_type' => 'surat_magang',
            ], 200),
            'http://localhost/mbkm_fakultas/public/api/v1/infor-arsip/webhook/document-published*' => Http::response([
                'status' => 'success',
                'message' => 'Dokumen resmi terbit dan diverifikasi.',
            ], 200),
        ]);

        // 3. Jalankan Queue Job (Fase 3 aktif)
        $job = new ProcessDocumentIssuanceJob($attempt->id);
        $job->handle(
            app(MbkmVerificationService::class),
            app(DocumentStorageService::class),
            app(AuditService::class),
            app(QrGeneratorService::class),
            app(PdfStampingService::class),
            app(WebhookDispatcherService::class)
        );

        // 4. Verifikasi State Akhir
        $attemptFresh = $attempt->fresh();
        $this->assertEquals(IssuanceState::ISSUED, $attemptFresh->state);
        $this->assertNotNull($attemptFresh->document_id);

        // 5. Verifikasi Record Dokumen Resmi
        $document = Document::with('documentApproval')->findOrFail($attemptFresh->document_id);
        $this->assertEquals('issued', $document->status->value);
        $this->assertEquals('4001/Un.17/F.IV.J.3/PP.001/XI/2026', $document->document_number);
        $this->assertNotEmpty($document->final_pdf_path);
        $this->assertNotEmpty($document->final_pdf_sha256);
        $this->assertNotNull($document->documentApproval);

        // 6. Verifikasi Berkas Fisik Final Tersimpan di Private Storage & Staging Bersih
        $storage = app(DocumentStorageService::class);
        $this->assertTrue($storage->exists($document->final_pdf_path));
        $this->assertFalse($storage->exists($storage->getStagingPath($attempt->id)));
    }

    /**
     * 04. Uji Endpoint IA-03: Unduh PDF final resmi dengan autentikasi Bearer API Key.
     */
    public function test_04_download_endpoint_ia_03_delivers_final_pdf(): void
    {
        [$file] = $this->createValidPdf();
        $storage = app(DocumentStorageService::class);
        $docId = Str::uuid()->toString();
        $finalPath = $storage->storeFinalPdf($docId, file_get_contents($file->getRealPath()));
        $hash = hash_file('sha256', $storage->getAbsolutePath($finalPath));

        $document = Document::create([
            'id' => $docId,
            'application_id' => $this->appClient->id,
            'source_document_id' => 'SURAT-001',
            'approval_ref' => 'SK-001',
            'idempotency_key' => Str::uuid()->toString(),
            'document_number' => '4001/Un.17/F.IV.J.3/PP.001/XI/2026',
            'document_type' => 'surat_magang',
            'applicant_name' => 'Budi',
            'verification_token_hash' => hash('sha256', 'dummy_token'),
            'final_pdf_path' => $finalPath,
            'final_pdf_sha256' => $hash,
            'status' => 'issued',
            'issued_at' => now(),
        ]);

        $res = $this->withHeader('Authorization', 'Bearer ' . $this->rawApiKey)
            ->get("/api/v1/documents/{$document->id}/download");

        $res->assertStatus(200);
        $res->assertHeader('Content-Type', 'application/pdf');
        $res->assertHeader('X-Document-SHA256', $hash);
    }

    /**
     * 05. Uji Otorisasi IA-03: Aplikasi B dilarang mengunduh dokumen milik Aplikasi A (IDOR Protection).
     */
    public function test_05_download_endpoint_ia_03_blocks_cross_app_access(): void
    {
        [$file] = $this->createValidPdf();
        $storage = app(DocumentStorageService::class);
        $docId = Str::uuid()->toString();
        $finalPath = $storage->storeFinalPdf($docId, file_get_contents($file->getRealPath()));

        $document = Document::create([
            'id' => $docId,
            'application_id' => $this->appClient->id,
            'source_document_id' => 'SURAT-001',
            'approval_ref' => 'SK-001',
            'idempotency_key' => Str::uuid()->toString(),
            'document_number' => '4001/Un.17/F.IV.J.3/PP.001/XI/2026',
            'document_type' => 'surat_magang',
            'applicant_name' => 'Budi',
            'verification_token_hash' => hash('sha256', 'dummy_token'),
            'final_pdf_path' => $finalPath,
            'final_pdf_sha256' => 'dummy_hash',
            'status' => 'issued',
            'issued_at' => now(),
        ]);

        // Client lain
        IntegratedApplication::create([
            'code' => 'other_app',
            'name' => 'Other Application',
            'credential_hash' => hash('sha256', 'other_key_secret'),
            'is_active' => true,
        ]);

        $res = $this->withHeader('Authorization', 'Bearer other_key_secret')
            ->getJson("/api/v1/documents/{$document->id}/download");

        $res->assertStatus(404);
        $res->assertJson(['error' => 'ERR_DOCUMENT_NOT_FOUND']);
    }

    /**
     * 06. Uji Endpoint PUB-01: Verifikasi publik QR Code menampilkan data dokumen resmi secara aman.
     */
    public function test_06_public_qr_verification_endpoint_pub_01_valid_document(): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $document = Document::create([
            'id' => Str::uuid()->toString(),
            'application_id' => $this->appClient->id,
            'source_document_id' => 'SURAT-PUB-01',
            'approval_ref' => 'SK-PUB-01',
            'idempotency_key' => Str::uuid()->toString(),
            'document_number' => '4001/Un.17/F.IV.J.3/PP.001/XI/2026',
            'document_type' => 'surat_magang',
            'applicant_name' => 'Siti Aminah',
            'verification_token_hash' => $tokenHash,
            'final_pdf_path' => 'documents/final/dummy.pdf',
            'final_pdf_sha256' => 'dummy_hash',
            'status' => 'issued',
            'issued_at' => now(),
        ]);

        $res = $this->get("/v/{$rawToken}");

        $res->assertStatus(200);
        $res->assertSee('DOKUMEN RESMI TERVERIFIKASI');
        $res->assertSee('4001/Un.17/F.IV.J.3/PP.001/XI/2026');
        $res->assertSee('Siti Aminah');
    }

    /**
     * 07. Uji Endpoint PUB-01: Token QR acak atau tidak valid mengembalikan 404.
     */
    public function test_07_public_qr_verification_endpoint_pub_01_invalid_token(): void
    {
        $invalidToken = bin2hex(random_bytes(32));

        $res = $this->get("/v/{$invalidToken}");

        $res->assertStatus(404);
        $res->assertSee('Dokumen Tidak Valid');
    }
}

