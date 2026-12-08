# LAPORAN AUDIT KONDISI AWAL FASE 2 — API INTEGRATION INFOR-ARSIP
## Evaluasi Kesiapan Kode Sumber, Skema PostgreSQL, dan Analisis Kontrak

**Tanggal Audit:** 23 November 2026  
**Aplikasi:** Infor-Arsip (Laravel 12.73.0 / PostgreSQL 13+)  
**Sistem Mitra:** MBKM Fakultas (Laravel 12 / MySQL)  
**Dokumen Acuan:**
1. `DOKUMENTASI_API_INFOR_ARSIP.md` (Versi 1.0, 23 November 2026)
2. `07_LAPORAN_PENERAPAN_DOKUMENTASI_API_INFOR_ARSIP.md`
3. `PONDASI_PENGEMBANGAN_INFOR_ARSIP.md`, `04_KONTRAK_API.md`, `05_STATUS_IMPLEMENTASI.md`, `06_ERD_DATABASE.md`

---

## 1. RINGKASAN EKSEKUTIF

Audit pra-implementasi Fase 2 dilakukan untuk memverifikasi kesiapan teknis backend Infor-Arsip sebelum membangun endpoint `POST /api/v1/documents/issue` dan integrasi ke MBKM Fakultas.

Hasil audit mengonfirmasi:
- **Fondasi Fase 1 Lulus 100%:** 16 pengujian otomatis (44 assertions) pada `Phase1FoundationTest` lulus sempurna di atas basis data PostgreSQL `infor_arsip_testing`.
- **Skema 8 Tabel Inti Terpasang:** Seluruh tabel PostgreSQL (`users`, `integrated_applications`, `documents`, `document_approvals`, `issuance_attempts`, `webhook_deliveries`, `audit_logs`, `security_events`) telah memiliki UUID primary keys, foreign keys, unique constraints, dan index yang sesuai dengan `06_ERD_DATABASE.md`.
- **Fase 2 Berstatus PENDING:** Direktori `routes/api.php`, controller API, middleware autentikasi Bearer API key antar-aplikasi, dan job antrean belum tersedia.
- **Konflik Kontrak Berhasil Diidentifikasi & Ditemukan Solusi Kompatibel:** Respons `202 Accepted` pada kontrak mencantumkan `document_id`, sementara tabel `documents` secara arsitektur hanya menampung dokumen yang telah resmi terbit (`issued`). Solusi teknis yang aman dan kompatibel dengan MBKM telah dirancang tanpa melanggar *foreign key constraint* maupun menciptakan arsip fiktif.

---

## 2. INVENTARIS STRUKTUR KODE SUMBER & KOMPONEN EKSISTING

### 2.1. Framework & Lingkungan Eksekusi
- **Framework:** Laravel 12.73.0
- **PHP Version:** PHP 8.5.6 (CLI)
- **Database Driver:** `pdo_pgsql`
- **Database Dev & Testing:** PostgreSQL 127.0.0.1:5432 (`infor_arsip_dev` & `infor_arsip_testing`)
- **Queue Driver:** `database` (produksi/dev) & `sync` (testing)
- **Cache & Session:** `database` (dev) & `array` (testing)
- **Storage Disk:** `local` dan `private` disetel ke `storage_path('app/private')` dengan `'serve' => false`.

### 2.2. Model & Enums
- **Model Eloquent:**
  - `User`: Dibatasi tepat 1 akun Administrator.
  - `IntegratedApplication`: Mengelola API key (hash SHA-256) dan webhook secret (terenkripsi).
  - `Document`: Master arsip permanen (immutable, delete diblokir).
  - `DocumentApproval`: Relasi 1:1 ketat dengan `Document`.
  - `IssuanceAttempt`: Mengelola state machine penerbitan asinkron dan idempotensi `(application_id, idempotency_key)`.
  - `WebhookDelivery`: Antrean notifikasi webhook.
  - `AuditLog`: Log append-only (update dan delete diblokir).
  - `SecurityEvent`: Pencatatan anomali keamanan.
- **Enums:**
  - `DocumentType`: Eksklusif `surat_magang`.
  - `DocumentStatus`: `issued`, `revoked`.
  - `IssuanceState`: `received`, `processing`, `issued`, `failed`, `unknown`.
  - `WebhookState`: `pending`, `delivered`, `retrying`, `failed`.
  - `SecuritySeverity`: `low`, `medium`, `high`, `critical`.

### 2.3. Services Eksisting
- `IntegratedApplicationService`: Mengelola provision, rotasi key, pencabutan (`revokeMbkm`), dan autentikasi dasar (`authenticate(string $rawApiKey)`).
- `DocumentStorageService`: Isolasi private storage (`staging/` dan `documents/final/`), sanitasi anti-path-traversal, dan komputasi SHA-256.
- `AuditService`: Pencatatan log terstruktur dengan redaksi otomatis data sensitif (`password`, `api_key`, `secret`, `credential`).
- `AdminService`: Penegakan batas tepat 1 akun Admin.

### 2.4. Routes & Middleware Saat Ini
- `routes/web.php`: Hanya rute root (`/`).
- `routes/console.php`: Perintah Artisan `infor-arsip:provision-admin` dan `infor-arsip:setup-mbkm`.
- `routes/api.php`: **Belum dibuat**. Routing API belum diregistrasikan pada `bootstrap/app.php`.

---

## 3. AUDIT SKEMA POSTGRESQL & ANALISIS GAP FASE 2

### 3.1. Tabel `issuance_attempts`
Kolom saat ini:
- `id` (UUID PK)
- `application_id` (FK to `integrated_applications`)
- `source_document_id` (varchar 100)
- `approval_ref` (varchar 100)
- `idempotency_key` (UUID)
- `request_fingerprint` (char 64)
- `document_id` (FK to `documents`, nullable)
- `state` (varchar 30, default 'received')
- `failure_code` (varchar 100, nullable)
- `failure_reason` (text, nullable)
- `failed_at` (timestamptz, nullable)
- `created_at`, `updated_at` (timestamptz)
- Unique index: `uq_issuance_app_idempotency (application_id, idempotency_key)`

**Temuan Gap:**
Pada alur asinkron, controller menerima metadata permohonan (`document_number`, `document_type`, `applicant_name`, `approver_name`, `preliminary_pdf_hash`, dll.). Metadata ini diperlukan oleh Queue Worker untuk melakukan verifikasi silang ke MBKM dan persiapan pembuatan `document_approvals` pada Fase 3.
**Rekomendasi Non-Destruktif:**
Tambahkan kolom `payload` (`jsonb`, nullable) pada tabel `issuance_attempts` melalui migrasi baru `add_payload_to_issuance_attempts_table`.

---

## 4. ANALISIS KONFLIK KONTRAK & KEPUTUSAN ARSITEKTUR

### 4.1. Konflik `document_id` pada Respons 202 vs Skema Database
- **Permasalahan:**
  Kontrak `DOKUMENTASI_API_INFOR_ARSIP.md` Section 4.1 menyatakan respons `202 Accepted` mengembalikan:
  ```json
  {
    "status": "processing",
    "message": "Permintaan penerbitan dokumen diterima dan sedang diproses dalam antrean.",
    "document_id": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d",
    "idempotency_key": "c9a646d3-9c61-4cc9-bc8c-8e434f8a9e22",
    "state": "received",
    "created_at": "2026-11-23T10:50:00Z"
  }
  ```
  Di sisi lain, ERD dan aturan ketat menyatakan tabel `documents` **hanya boleh berisi dokumen yang telah resmi terbit (`issued`)**, dan kolom `issuance_attempts.document_id` memiliki foreign key constraint `ON DELETE RESTRICT` yang melarang pencatatan ID yang belum ada di tabel `documents`.
- **Keputusan Kompatibilitas:**
  1. Pada respons `202 Accepted`, kembalikan `id` dari `IssuanceAttempt` (UUID) pada field `document_id`.
  2. Di sisi MBKM (sebagaimana telah diuji pada `SecurityAndIntegrationTest` Uji 20), MBKM menyimpan nilai ini ke `surat_persetujuans.infor_arsip_doc_id` sebagai tracking ID transaksi antrean.
  3. Ketika dokumen selesai distempel pada Fase 3, entitas `documents` baru dibuat dengan UUID tersendiri, direlasikan ke `issuance_attempts.document_id`, dan webhook MB-02 mengirimkan `document_id` definitif tersebut.
  4. Solusi ini menjaga integritas relasional PostgreSQL 100%, tidak menciptakan arsip palsu, dan kompatibel penuh dengan kontrak MBKM.

### 4.2. Penyeragaman Konvensi URL & Prefix
- Menghindari duplikasi `/api/v1` bila environment menggunakan `INFOR_ARSIP_ORIGIN` atau `INFOR_ARSIP_BASE_URL`.
- Routing API di Infor-Arsip didaftarkan pada prefix `/api/v1` sesuai konvensi kontrak.

---

## 5. RENCANA KERJA IMPLEMENTASI FASE 2

1. **Registrasi Routing API:** Mendaftarkan `api: __DIR__.'/../routes/api.php'` pada `bootstrap/app.php`.
2. **Middleware Autentikasi API:** Membuat `App\Http\Middleware\AuthenticateIntegratedApplication` dengan verifikasi hash SHA-256, pengecekan `is_active` dan `revoked_at`, serta proteksi pencatatan rahasia di log.
3. **Migrasi Payload:** Membuat migrasi non-destruktif untuk menambahkan kolom `payload` (`jsonb`) ke `issuance_attempts`.
4. **Form Request & Validasi Ketat:** Membuat `App\Http\Requests\IssueDocumentRequest` dengan validasi MIME, magic bytes `%PDF-`, SHA-256 checksum matching, dan pembatasan eksklusif `document_type = 'surat_magang'`.
5. **Controller IA-01:** Membuat `App\Http\Controllers\Api\DocumentIssuanceController` dengan logika idempotency fingerprint, database transaction, penyimpanan file di private staging, dan respons `202 Accepted`.
6. **Klien Verifikasi MBKM:** Membuat `App\Services\MbkmVerificationService` untuk melakukan pemanggilan aman ke `POST /api/v1/infor-arsip/verify-approval`.
7. **Queue Worker Job:** Membuat `App\Jobs\ProcessDocumentIssuanceJob` untuk menangani transisi state (`received` -> `processing` -> `verification`), pencegahan balapan worker ganda, dan handoff ke Fase 3.
8. **Pengujian Komprehensif:** Menyusun 18 skenario uji pada `tests/Feature/Phase2ApiIntegrationTest.php`.
