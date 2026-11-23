<?php

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\IssuanceState;
use App\Enums\SecuritySeverity;
use App\Enums\WebhookState;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentApproval;
use App\Models\IntegratedApplication;
use App\Models\IssuanceAttempt;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\AdminService;
use App\Services\DocumentStorageService;
use App\Services\IntegratedApplicationService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class Phase1FoundationTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 1. Pengujian Migration PostgreSQL dan integritas 8 tabel inti.
     */
    public function test_01_postgresql_migrations_and_schema_integrity(): void
    {
        $tables = [
            'users',
            'integrated_applications',
            'documents',
            'document_approvals',
            'issuance_attempts',
            'webhook_deliveries',
            'audit_logs',
            'security_events',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabel [{$table}] wajib ada pada schema database.");
        }

        $this->assertTrue(Schema::hasColumns('documents', [
            'id', 'application_id', 'source_document_id', 'approval_ref',
            'idempotency_key', 'document_number', 'document_type',
            'verification_token_hash', 'final_pdf_path', 'final_pdf_sha256',
            'status', 'issued_at', 'revoked_at', 'revoked_by_user_id', 'revocation_reason'
        ]));
    }

    /**
     * 2. Pengujian Foreign key dan unique constraint.
     */
    public function test_02_foreign_key_and_unique_constraints(): void
    {
        // Foreign key constraint test: invalid application_id
        $this->expectException(QueryException::class);

        Document::create([
            'application_id' => Str::uuid()->toString(), // non-existent app
            'source_document_id' => 'SRC-DOC-999',
            'approval_ref' => 'APV-REF-999',
            'idempotency_key' => Str::uuid()->toString(),
            'document_number' => 'B-01/TEST/2026',
            'document_type' => DocumentType::SURAT_MAGANG,
            'applicant_name' => 'Fulan',
            'verification_token_hash' => hash('sha256', 'token-test'),
            'final_pdf_path' => 'documents/final/test.pdf',
            'final_pdf_sha256' => hash('sha256', 'content'),
            'status' => DocumentStatus::ISSUED,
            'issued_at' => now(),
        ]);
    }

    /**
     * 3. Pengujian UUID primary key.
     */
    public function test_03_uuid_primary_keys_generation(): void
    {
        $app = IntegratedApplication::create([
            'code' => 'test-app-' . Str::random(6),
            'name' => 'Test App',
            'credential_hash' => hash('sha256', 'dummy-key'),
            'is_active' => true,
        ]);

        $this->assertTrue(Str::isUuid($app->id));
    }

    /**
     * 4. Pengujian Hubungan model (Eloquent relationships).
     */
    public function test_04_model_relationships(): void
    {
        $app = IntegratedApplication::create([
            'code' => 'mbkm-rel-test-' . Str::random(6),
            'name' => 'MBKM Relasi Test',
            'credential_hash' => hash('sha256', 'secret'),
            'is_active' => true,
        ]);

        $document = Document::create([
            'application_id' => $app->id,
            'source_document_id' => 'SRC-REL-' . Str::random(8),
            'approval_ref' => 'APV-REL-' . Str::random(8),
            'idempotency_key' => Str::uuid()->toString(),
            'document_number' => 'B-REL/2026',
            'document_type' => DocumentType::SURAT_MAGANG,
            'applicant_name' => 'Mahasiswa Test',
            'verification_token_hash' => hash('sha256', Str::random(32)),
            'final_pdf_path' => 'documents/final/rel.pdf',
            'final_pdf_sha256' => hash('sha256', 'dummy-pdf'),
            'status' => DocumentStatus::ISSUED,
            'issued_at' => now(),
        ]);

        $approval = DocumentApproval::create([
            'document_id' => $document->id,
            'source_approval_id' => 'SRC-APV-01',
            'approver_name' => 'Dr. Kaprodi, M.T.',
            'approver_title' => 'Ketua Program Studi',
            'organization' => 'UIN SMH Banten',
            'department' => 'Informatika',
            'approved_at' => now(),
            'preliminary_pdf_sha256' => hash('sha256', 'preliminary'),
        ]);

        $attempt = IssuanceAttempt::create([
            'application_id' => $app->id,
            'source_document_id' => $document->source_document_id,
            'approval_ref' => $document->approval_ref,
            'idempotency_key' => $document->idempotency_key,
            'request_fingerprint' => hash('sha256', 'fp'),
            'document_id' => $document->id,
            'state' => IssuanceState::ISSUED,
        ]);

        $webhook = WebhookDelivery::create([
            'issuance_attempt_id' => $attempt->id,
            'event_id' => Str::uuid()->toString(),
            'event_type' => 'document.published',
            'state' => WebhookState::DELIVERED,
        ]);

        // Assert relationships
        $this->assertEquals($app->id, $document->application->id);
        $this->assertEquals($document->id, $approval->document->id);
        $this->assertEquals($document->id, $app->documents->first()->id);
        $this->assertEquals($attempt->id, $webhook->issuanceAttempt->id);
    }

    /**
     * 5. Pengujian Eksklusivitas surat_magang.
     */
    public function test_05_exclusivity_of_surat_magang(): void
    {
        $this->assertEquals('surat_magang', DocumentType::SURAT_MAGANG->value);
        $this->assertCount(1, DocumentType::cases());
    }

    /**
     * 6. Pengujian Pencegahan akun Admin kedua melalui aplikasi.
     */
    public function test_06_prevention_of_second_admin_account(): void
    {
        $adminService = app(AdminService::class);

        // Clear any users inside transaction first if present
        User::query()->delete();

        // Create the 1st admin (must succeed)
        $admin1 = $adminService->provisionAdmin('Admin Utama', 'admin@infor-arsip.test', 'Rahasia12345');
        $this->assertNotNull($admin1->id);

        // Attempt to create a 2nd admin via service (must throw DomainException)
        $this->expectException(DomainException::class);
        $adminService->provisionAdmin('Admin Kedua', 'admin2@infor-arsip.test', 'RahasiaLain12345');
    }

    /**
     * 7. Pengujian Tidak adanya registrasi publik.
     */
    public function test_07_absence_of_public_registration_routes(): void
    {
        $responseGet = $this->get('/register');
        $responseGet->assertStatus(404);

        $responsePost = $this->post('/register', [
            'name' => 'Penyerang',
            'email' => 'hacker@example.com',
            'password' => 'password123',
        ]);
        $responsePost->assertStatus(404);
    }

    /**
     * 8. Pengujian Penyimpanan hash password.
     */
    public function test_08_password_hash_storage(): void
    {
        User::query()->delete();
        $adminService = app(AdminService::class);
        $rawPassword = 'PasswordSangatKuat!@#99';

        $admin = $adminService->provisionAdmin('Admin Hash Test', 'adm-hash@test.local', $rawPassword);

        // Password in DB must NOT match raw password
        $this->assertNotEquals($rawPassword, $admin->password);
        $this->assertTrue(Hash::check($rawPassword, $admin->password));
    }

    /**
     * 9. Pengujian Penyimpanan dan verifikasi hash API key.
     */
    public function test_09_api_key_hash_storage_and_verification(): void
    {
        $appService = app(IntegratedApplicationService::class);
        $rawApiKey = 'mbkm_service_key_' . Str::random(40);
        $rawSecret = 'webhook_hmac_secret_' . Str::random(32);

        $app = $appService->provisionMbkm($rawApiKey, $rawSecret);

        // Raw key must NOT be stored directly in credential_hash
        $this->assertNotEquals($rawApiKey, $app->credential_hash);
        $this->assertEquals(hash('sha256', $rawApiKey), $app->credential_hash);

        // Verification tests
        $this->assertTrue($app->verifyApiKey($rawApiKey));
        $this->assertFalse($app->verifyApiKey('invalid-api-key'));

        // Authenticate service test
        $authedApp = $appService->authenticate($rawApiKey);
        $this->assertNotNull($authedApp);
        $this->assertEquals($app->id, $authedApp->id);
    }

    /**
     * 10. Pengujian Status pencabutan kredensial.
     */
    public function test_10_credential_revocation_status(): void
    {
        $appService = app(IntegratedApplicationService::class);
        $rawApiKey = 'mbkm_revokable_' . Str::random(32);
        $rawSecret = 'secret_' . Str::random(20);

        $app = $appService->provisionMbkm($rawApiKey, $rawSecret);
        $this->assertTrue($app->isActive());

        // Revoke
        $appService->revokeMbkm();
        $app->refresh();

        $this->assertTrue($app->isRevoked());
        $this->assertFalse($app->isActive());
        $this->assertFalse($app->verifyApiKey($rawApiKey));
        $this->assertNull($appService->authenticate($rawApiKey));
    }

    /**
     * 11. Pengujian Perlindungan private storage dan anti-traversal.
     */
    public function test_11_private_storage_protection_and_anti_traversal(): void
    {
        $storageService = app(DocumentStorageService::class);

        // Filesystem serve configuration check
        $localConfig = config('filesystems.disks.local');
        $this->assertFalse($localConfig['serve'] ?? true);

        // Path traversal test
        $this->expectException(InvalidArgumentException::class);
        $storageService->getAbsolutePath('../../../etc/passwd');
    }

    /**
     * 12. Pengujian State awal issuance attempt.
     */
    public function test_12_initial_state_of_issuance_attempt(): void
    {
        $app = IntegratedApplication::create([
            'code' => 'mbkm-state-' . Str::random(6),
            'name' => 'State Test',
            'credential_hash' => hash('sha256', 'key'),
            'is_active' => true,
        ]);

        $attempt = IssuanceAttempt::create([
            'application_id' => $app->id,
            'source_document_id' => 'SRC-STATE-01',
            'approval_ref' => 'APV-STATE-01',
            'idempotency_key' => Str::uuid()->toString(),
            'request_fingerprint' => hash('sha256', 'fp'),
            'state' => IssuanceState::RECEIVED,
        ]);

        $this->assertEquals(IssuanceState::RECEIVED, $attempt->state);

        $attempt->markProcessing();
        $this->assertEquals(IssuanceState::PROCESSING, $attempt->fresh()->state);

        $attempt->markFailed('ERR_CODE', 'Reason');
        $this->assertEquals(IssuanceState::FAILED, $attempt->fresh()->state);
        $this->assertNotNull($attempt->fresh()->failed_at);
    }

    /**
     * 13. Pengujian Pencegahan duplikasi idempotency key.
     */
    public function test_13_prevention_of_duplicate_idempotency_key(): void
    {
        $app = IntegratedApplication::create([
            'code' => 'mbkm-idem-' . Str::random(6),
            'name' => 'Idempotency Test',
            'credential_hash' => hash('sha256', 'key'),
            'is_active' => true,
        ]);

        $idempotencyKey = Str::uuid()->toString();

        IssuanceAttempt::create([
            'application_id' => $app->id,
            'source_document_id' => 'SRC-IDEM-01',
            'approval_ref' => 'APV-IDEM-01',
            'idempotency_key' => $idempotencyKey,
            'request_fingerprint' => hash('sha256', 'fp1'),
            'state' => IssuanceState::RECEIVED,
        ]);

        // Attempting to create duplicate (application_id, idempotency_key) must violate unique constraint
        $this->expectException(QueryException::class);

        IssuanceAttempt::create([
            'application_id' => $app->id,
            'source_document_id' => 'SRC-IDEM-02',
            'approval_ref' => 'APV-IDEM-02',
            'idempotency_key' => $idempotencyKey, // DUPLICATE KEY
            'request_fingerprint' => hash('sha256', 'fp2'),
            'state' => IssuanceState::RECEIVED,
        ]);
    }

    /**
     * 14. Pengujian Perlindungan terhadap penghapusan arsip resmi.
     */
    public function test_14_protection_against_deletion_of_official_documents(): void
    {
        $app = IntegratedApplication::create([
            'code' => 'mbkm-del-' . Str::random(6),
            'name' => 'Delete Test',
            'credential_hash' => hash('sha256', 'key'),
            'is_active' => true,
        ]);

        $document = Document::create([
            'application_id' => $app->id,
            'source_document_id' => 'SRC-DEL-01',
            'approval_ref' => 'APV-DEL-01',
            'idempotency_key' => Str::uuid()->toString(),
            'document_number' => 'B-DEL/2026',
            'document_type' => DocumentType::SURAT_MAGANG,
            'applicant_name' => 'Mahasiswa Tetap',
            'verification_token_hash' => hash('sha256', Str::random(32)),
            'final_pdf_path' => 'documents/final/immutable.pdf',
            'final_pdf_sha256' => hash('sha256', 'content'),
            'status' => DocumentStatus::ISSUED,
            'issued_at' => now(),
        ]);

        // Deleting official document must throw DomainException
        $this->expectException(DomainException::class);
        $document->delete();
    }
}
