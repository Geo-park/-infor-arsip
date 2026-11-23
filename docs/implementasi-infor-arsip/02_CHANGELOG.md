# CHANGELOG PERANCANGAN & INISIALISASI FONDASI INFOR-ARSIP
## Log Perubahan Arsitektur, Entitas Basis Data, dan Spesifikasi Komponen (Versi 1.0)

**Proyek:** Infor-Arsip — Sistem Pengarsipan & Verifikasi Dokumen Magang  
**Institusi:** Program Studi Informatika, UIN Sultan Maulana Hasanuddin Banten  
**Tanggal Rilis Dokumen:** 23 November 2026  
**Auditor & Lead Architect:** Senior Laravel Architect, Security Engineer, & Integration Engineer  

Dokumen ini mencatat seluruh inisialisasi rancangan, penetapan skema data, konfigurasi keamanan, dan perancangan modul kode sumber aplikasi Infor-Arsip sesuai acuan `PONDASI_PENGEMBANGAN_INFOR_ARSIP.md`.

---

## 1. INISIALISASI STRUKTUR & TATA KELOLA REPOSITORI

- **Tipe Perubahan:** Inisialisasi Repositori & Dokumentasi Arsitektur
- **Alasan:** Menetapkan acuan baku pengembangan aplikasi Infor-Arsip agar mandiri, terhindar dari penyimpangan ruang lingkup (*scope creep*), dan selaras dengan sistem mitra MBKM.
- **Sebelum:** Direktori `c:\Users\subag\Documents\mbkm\infor-arsip` hanya memuat dokumen `PONDASI_PENGEMBANGAN_INFOR_ARSIP.md` tanpa struktur repositori formal dan tanpa dokumentasi pendukung.
- **Sesudah:**
  1. Repositori Git lokal diinisialisasi (`git init`) pada branch `master`.
  2. Direktori `docs/implementasi-infor-arsip/` dibentuk untuk menampung 5 pilar dokumentasi audit dan implementasi berkala:
     - `01_AUDIT_FONDASI.md` (Analisis kesiapan lingkungan dan audit batas interoperabilitas).
     - `02_CHANGELOG.md` (Catatan detail evolusi arsitektur dan skema sistem).
     - `03_HASIL_TESTING.md` (Kriteria penerimaan pengujian dan matriks pembuktian empiris).
     - `04_KONTRAK_API.md` (Spesifikasi protokol pertukaran data dua arah dan webhook).
     - `05_STATUS_IMPLEMENTASI.md` (Roadmap tahapan, status kesiapan, dan daftar blokade).
- **Dampak terhadap Sistem:** Menjamin seluruh proses rekayasa perangkat lunak terpantau secara transparan dan terverifikasi.
- **Risiko & Rollback:** Nol risiko regresi; seluruh dokumen menggunakan format Markdown standar.

---

## 2. PERANCANGAN 8 ENTITAS INTI BASIS DATA POSTGRESQL

Berikut rancangan struktur tabel PostgreSQL yang ditetapkan untuk implementasi pada migrasi Fase 1:

### 2.1. Tabel `users` (Satu Akun Admin Operasional)
- **Tipe Perubahan:** Desain Entitas Baru
- **Rincian Skema:**
  ```sql
  CREATE TABLE users (
      id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
      name VARCHAR(255) NOT NULL,
      email VARCHAR(255) UNIQUE NOT NULL,
      password VARCHAR(255) NOT NULL,
      is_active BOOLEAN NOT NULL DEFAULT TRUE,
      last_login_at TIMESTAMP WITH TIME ZONE NULL,
      created_at TIMESTAMP WITH TIME ZONE NOT NULL,
      updated_at TIMESTAMP WITH TIME ZONE NOT NULL
  );
  ```
- **Ketetapan:** Hanya menampung tepat 1 akun administrator resmi Infor-Arsip. Tidak ada pendaftaran mandiri (*open registration*), tidak ada role berjenjang.

### 2.2. Tabel `integrated_applications` (Kredensial Aplikasi Mitra MBKM)
- **Tipe Perubahan:** Desain Entitas Baru
- **Rincian Skema:**
  ```sql
  CREATE TABLE integrated_applications (
      id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
      code VARCHAR(50) UNIQUE NOT NULL, -- nilai tetap: 'mbkm'
      name VARCHAR(255) NOT NULL,
      credential_hash VARCHAR(255) NOT NULL, -- sha256 atau bcrypt dari API Key
      webhook_secret_hash VARCHAR(255) NOT NULL,
      is_active BOOLEAN NOT NULL DEFAULT TRUE,
      revoked_at TIMESTAMP WITH TIME ZONE NULL,
      last_used_at TIMESTAMP WITH TIME ZONE NULL,
      created_at TIMESTAMP WITH TIME ZONE NOT NULL,
      updated_at TIMESTAMP WITH TIME ZONE NOT NULL
  );
  ```
- **Ketetapan:** API Key mentah tidak disimpan di basis data. Kredensial dapat dicabut seketika via `revoked_at` tanpa menghapus dokumen yang telah terbit sebelumnya.

### 2.3. Tabel `documents` (Master Arsip Surat Magang)
- **Tipe Perubahan:** Desain Entitas Baru
- **Rincian Skema:**
  ```sql
  CREATE TABLE documents (
      id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
      application_id UUID NOT NULL REFERENCES integrated_applications(id),
      source_document_id VARCHAR(100) NOT NULL,
      approval_ref VARCHAR(100) NOT NULL,
      idempotency_key UUID NOT NULL,
      document_number VARCHAR(100) NOT NULL,
      document_type VARCHAR(50) NOT NULL DEFAULT 'surat_magang',
      applicant_name VARCHAR(255) NOT NULL, -- nama mahasiswa (private)
      applicant_reference VARCHAR(100) NULL, -- NIM / ID unik pemohon (private)
      verification_token_hash CHAR(64) UNIQUE NOT NULL, -- SHA-256 dari token publik QR
      final_pdf_path VARCHAR(500) NOT NULL,
      final_pdf_sha256 CHAR(64) NOT NULL,
      status VARCHAR(20) NOT NULL DEFAULT 'issued', -- 'issued' | 'revoked'
      issued_at TIMESTAMP WITH TIME ZONE NOT NULL,
      revoked_at TIMESTAMP WITH TIME ZONE NULL,
      revoked_by_user_id UUID NULL REFERENCES users(id),
      revocation_reason TEXT NULL,
      created_at TIMESTAMP WITH TIME ZONE NOT NULL,
      updated_at TIMESTAMP WITH TIME ZONE NOT NULL,
      CONSTRAINT uq_documents_app_source UNIQUE (application_id, source_document_id),
      CONSTRAINT uq_documents_app_approval UNIQUE (application_id, approval_ref)
  );
  CREATE INDEX idx_documents_token_hash ON documents(verification_token_hash);
  CREATE INDEX idx_documents_idempotency ON documents(idempotency_key);
  ```
- **Ketetapan:** Tabel ini **hanya menampung dokumen yang telah berstatus `issued`**. Proses yang masih berjalan atau gagal tidak disimpan di tabel ini melainkan di `issuance_attempts`.

### 2.4. Tabel `document_approvals` (Metadata Persetujuan Kaprodi)
- **Tipe Perubahan:** Desain Entitas Baru
- **Rincian Skema:**
  ```sql
  CREATE TABLE document_approvals (
      id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
      document_id UUID UNIQUE NOT NULL REFERENCES documents(id) ON DELETE RESTRICT,
      source_approval_id VARCHAR(100) NOT NULL,
      approver_name VARCHAR(255) NOT NULL,
      approver_title VARCHAR(100) NOT NULL,
      organization VARCHAR(255) NOT NULL,
      department VARCHAR(255) NOT NULL,
      approved_at TIMESTAMP WITH TIME ZONE NOT NULL,
      preliminary_pdf_sha256 CHAR(64) NOT NULL,
      created_at TIMESTAMP WITH TIME ZONE NOT NULL,
      updated_at TIMESTAMP WITH TIME ZONE NOT NULL
  );
  ```

### 2.5. Tabel `issuance_attempts` (Deduplikasi & State Machine Transaksi)
- **Tipe Perubahan:** Desain Entitas Baru
- **Rincian Skema:**
  ```sql
  CREATE TABLE issuance_attempts (
      id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
      application_id UUID NOT NULL REFERENCES integrated_applications(id),
      source_document_id VARCHAR(100) NOT NULL,
      approval_ref VARCHAR(100) NOT NULL,
      idempotency_key UUID NOT NULL,
      request_fingerprint CHAR(64) NOT NULL,
      document_id UUID NULL REFERENCES documents(id),
      state VARCHAR(30) NOT NULL DEFAULT 'received', -- 'received','processing','issued','failed','unknown'
      failure_code VARCHAR(100) NULL,
      failure_reason TEXT NULL,
      failed_at TIMESTAMP WITH TIME ZONE NULL,
      created_at TIMESTAMP WITH TIME ZONE NOT NULL,
      updated_at TIMESTAMP WITH TIME ZONE NOT NULL,
      CONSTRAINT uq_issuance_app_idempotency UNIQUE (application_id, idempotency_key)
  );
  CREATE INDEX idx_issuance_state ON issuance_attempts(state);
  ```

### 2.6. Tabel `webhook_deliveries` (Distribusi Asinkron Notifikasi)
- **Tipe Perubahan:** Desain Entitas Baru
- **Rincian Skema:**
  ```sql
  CREATE TABLE webhook_deliveries (
      id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
      issuance_attempt_id UUID NOT NULL REFERENCES issuance_attempts(id),
      event_id UUID NOT NULL,
      event_type VARCHAR(50) NOT NULL, -- 'document.published' | 'document.failed'
      state VARCHAR(20) NOT NULL DEFAULT 'pending', -- 'pending','delivered','retrying','failed'
      attempt_count INT NOT NULL DEFAULT 0,
      last_error_code VARCHAR(50) NULL,
      last_error_message TEXT NULL,
      next_attempt_at TIMESTAMP WITH TIME ZONE NULL,
      created_at TIMESTAMP WITH TIME ZONE NOT NULL,
      updated_at TIMESTAMP WITH TIME ZONE NOT NULL
  );
  CREATE INDEX idx_webhook_state_next ON webhook_deliveries(state, next_attempt_at);
  ```

### 2.7. Tabel `audit_logs` (Jejak Rekam Mutlak)
- **Tipe Perubahan:** Desain Entitas Baru
- **Rincian Skema:**
  ```sql
  CREATE TABLE audit_logs (
      id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
      actor_type VARCHAR(50) NOT NULL, -- 'admin', 'application', 'system'
      actor_id VARCHAR(100) NULL,
      document_id UUID NULL,
      issuance_attempt_id UUID NULL,
      event_type VARCHAR(100) NOT NULL,
      context_sanitized JSONB NOT NULL DEFAULT '{}'::jsonb,
      ip_address VARCHAR(45) NULL,
      user_agent TEXT NULL,
      created_at TIMESTAMP WITH TIME ZONE NOT NULL
  );
  CREATE INDEX idx_audit_event_created ON audit_logs(event_type, created_at);
  ```

### 2.8. Tabel `security_events` (Pendeteksian Serangan & Anomali)
- **Tipe Perubahan:** Desain Entitas Baru
- **Rincian Skema:**
  ```sql
  CREATE TABLE security_events (
      id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
      application_id UUID NULL REFERENCES integrated_applications(id),
      category VARCHAR(50) NOT NULL, -- 'unauthorized', 'tampering', 'brute_force', 'ssrf_attempt'
      severity VARCHAR(20) NOT NULL, -- 'low', 'medium', 'high', 'critical'
      source_fingerprint VARCHAR(255) NOT NULL,
      action_taken VARCHAR(100) NOT NULL,
      resolved_at TIMESTAMP WITH TIME ZONE NULL,
      created_at TIMESTAMP WITH TIME ZONE NOT NULL
  );
  CREATE INDEX idx_security_cat_sev ON security_events(category, severity);
  ```

---

## 3. KEBIJAKAN ARSITEKTUR STORAGE & KEAMANAN BERKAS

1. **Private Storage Isolation:**
   - Direktori `storage/app/private/documents/final/` dikhususkan untuk PDF ber-QR resmi.
   - Direktori `storage/app/private/staging/` dikhususkan untuk PDF awal yang sedang diproses.
   - **Dilarang mengeksekusi `php artisan storage:link`** untuk berkas arsip final. Berkas hanya dapat diakses melalui controller yang terproteksi otorisasi Bearer Service Token.
2. **Atomic Write & Cleanup:**
   - PDF awal ditaruh di folder staging sementara.
   - Proses penempelan QR dilakukan secara lokal.
   - Setelah berkas selesai dan hash SHA-256 cocok, file dipindahkan (*rename/move*) ke folder final, lalu transaksi database di-commit.
   - Jika proses gagal di tengah jalan, seluruh file di staging segera dihapus secara bersih (*clean rollback*).

---

## 4. PERANCANGAN ANTREAN & PENGIRIMAN WEBHOOK

1. **Job Queue Worker:**
   - Pemrosesan penempelan QR dan verifikasi ke MBKM dipisahkan ke dalam antrean Laravel Queue (`ProcessDocumentIssuanceJob`).
   - Setiap job memiliki batas timeout 60 detik dan retry terbatas (maksimal 2x).
2. **Webhook Worker:**
   - Pengiriman notifikasi ke MBKM ditangani oleh `DeliverWebhookJob` secara terpisah dari job penerbitan dokumen.
   - Kegagalan pengiriman webhook **TIDAK MEMBATALKAN** dokumen yang telah berstatus `issued`.
   - Webhook menerapkan exponential backoff (retry ke-1: 30 detik, retry ke-2: 2 menit, retry ke-3: 10 menit).

---

## 5. RENCANA ROLLBACK & PENGUJIAN REGRESI

- Setiap migrasi skema tabel PostgreSQL wajib menyertakan fungsi `down()` yang konsisten dan teruji.
- Tidak ada operasi pengubahan data yang bersifat destruktif terhadap database MBKM Fakultas.
- Seluruh perancangan diuji melalui unit test dan feature test terisolasi sebelum masuk ke tahap integrasi staging.

---

## 6. REALISASI IMPLEMENTASI KODE SUMBER FASE 1 (23 NOVEMBER 2026)

### A. Kerangka Kerja & Basis Data
1. Inisialisasi framework **Laravel 12.73.0** dengan runtime PHP 8.5.6.
2. Konfigurasi driver PostgreSQL pada `.env` (`infor_arsip_dev`) dan `phpunit.xml` / `.env.testing` (`infor_arsip_testing`).
3. Pembuatan dan eksekusi 8 migration inti:
   - `0001_01_01_000000_create_users_table.php` (Tabel `users` dengan UUID PK, `is_active`, `last_login_at`, serta `sessions` UUID compatibility).
   - `2026_11_23_000001_create_integrated_applications_table.php` (Kredensial MBKM terenkripsi/hash).
   - `2026_11_23_000002_create_documents_table.php` (Master dokumen final `surat_magang`).
   - `2026_11_23_000003_create_document_approvals_table.php` (Metadata approval Kaprodi 1:1).
   - `2026_11_23_000004_create_issuance_attempts_table.php` (State machine penerbitan).
   - `2026_11_23_000005_create_webhook_deliveries_table.php` (Distribusi webhook dan retry).
   - `2026_11_23_000006_create_audit_logs_table.php` (Audit log append-only).
   - `2026_11_23_000007_create_security_events_table.php` (Deteksi insiden keamanan).

### B. Domain Models & Enums
1. Dibuat 5 PHP Enums:
   - `App\Enums\DocumentType` (`surat_magang`)
   - `App\Enums\DocumentStatus` (`issued`, `revoked`)
   - `App\Enums\IssuanceState` (`received`, `processing`, `issued`, `failed`, `unknown`)
   - `App\Enums\WebhookState` (`pending`, `delivered`, `retrying`, `failed`)
   - `App\Enums\SecuritySeverity` (`low`, `medium`, `high`, `critical`)
2. Dibuat 8 Model Eloquent:
   - `User`: Enforce single-admin limit via `booted()` event listener.
   - `IntegratedApplication`: Helper `verifyApiKey()`, `setApiKey()`, `setWebhookSecret()`, `getDecryptedWebhookSecret()`.
   - `Document`: Enforce immutable archive via deletion blocker, scope queries `issued` / `revoked`, method `revoke()`.
   - `DocumentApproval`: Relasi 1:1 dengan `Document`.
   - `IssuanceAttempt`: State machine transitions (`markProcessing`, `markIssued`, `markFailed`, `markUnknown`).
   - `WebhookDelivery`: State tracking and retry count.
   - `AuditLog`: Append-only enforcement via update & delete blockers.
   - `SecurityEvent`: Incident tracking.

### C. Services & CLI Commands
1. `App\Services\AuditService`: Pencatatan log terstruktur dengan sanitasi otomatis terhadap kata sandi dan token rahasia.
2. `App\Services\AdminService`: Pengelolaan provisioning akun Admin tunggal dan penegakan rate limiting login.
3. `App\Services\IntegratedApplicationService`: Pengelolaan kredensial MBKM, verifikasi token SHA-256, dan rotasi/pencabutan kunci.
4. `App\Services\DocumentStorageService`: Isolasi private disk (`serve => false`), sanitasi path terhadap directory traversal, dan komputasi SHA-256.
5. `App\Console\Commands\ProvisionAdminCommand` (`infor-arsip:provision-admin`).
6. `App\Console\Commands\SetupMbkmAppCommand` (`infor-arsip:setup-mbkm`).

### D. Private Storage Isolation
1. Dikonfigurasi `config/filesystems.php` dengan `'serve' => false` pada disk `local` dan `private`.
2. Dibuat direktori:
   - `storage/app/private/staging/`
   - `storage/app/private/documents/final/`
   masing-masing dilindungi dengan berkas `.gitignore`.
