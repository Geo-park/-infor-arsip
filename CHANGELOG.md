# CHANGELOG — INFOR-ARSIP

Semua perubahan signifikan pada proyek Infor-Arsip dicatat dalam dokumen ini.

---

## [Fase 2: API Integration Infor-Arsip] — 2026-11-23

### Ditambahkan (Added)
- **Routing API:**
  - Registrasi file `routes/api.php` di `bootstrap/app.php` dengan alias middleware `auth.app`.
  - Route `POST /api/v1/documents/issue` (IA-01) untuk penerbitan preliminary dokumen.
  - Route `GET /api/v1/documents/by-idempotency/{key}/status` untuk pemantauan status transaksi oleh aplikasi pengaju.
- **Middleware Keamanan:**
  - `App\Http\Middleware\AuthenticateIntegratedApplication`: Verifikasi Bearer API Key melalui pencocokan hash SHA-256 (`credential_hash`), pengecekan status aktif (`is_active = true`), status pencabutan (`revoked_at IS NULL`), audit logging untuk percobaan ilegal, dan pencatatan `last_used_at`.
- **Form Request & Validasi:**
  - `App\Http\Requests\IssueDocumentRequest`: Validasi ketat header `Idempotency-Key` (UUIDv4), ukuran file (maks 10MB), ekstensi biner PDF, dan pembatasan `document_type` eksklusif hanya `surat_magang` (MVP scope).
- **Controller & Penanganan File:**
  - `App\Http\Controllers\Api\DocumentIssuanceController`: Pemeriksaan magic bytes `%PDF-`, validasi kesesuaian biner SHA-256 (`preliminary_pdf_hash`), manajemen transaksi database atomik dengan pessimistic row lock, penyimpanan file privat terisolasi di `storage/app/private/staging/documents/{attempt_id}.pdf`, serta pengembalian respons `202 Accepted`.
- **Layanan Verifikasi Out-of-Band:**
  - `App\Services\MbkmVerificationService`: Client HTTP untuk cross-verification ke MBKM (`POST /api/v1/infor-arsip/verify-approval`), timeout 5s/10s, retry 3x dengan backoff pada connection failure, serta pemisahan error definitif (404/422 -> `failed`, staging dibersihkan) vs sementara (5xx/timeout -> `unknown`, staging dipertahankan).
- **Asynchronous Queue Worker:**
  - `App\Jobs\ProcessDocumentIssuanceJob`: State machine pemrosesan penerbitan dokumen (`received` -> `processing` -> `verification`).
- **Skema Database:**
  - Migration `database/migrations/2026_11_23_000008_add_payload_to_issuance_attempts_table.php`: Menambahkan kolom JSONB `payload` pada tabel `issuance_attempts`.
- **Konfigurasi Sistem:**
  - `config/infor_arsip.php`: Konfigurasi base URL MBKM, service token, endpoint verifikasi, timeout, retry, dan batas ukuran file.
- **Suite Pengujian Integrasi & Keamanan:**
  - `tests/Feature/Phase2ApiIntegrationTest.php`: 18 pengujian terotomasi menguji autentikasi, IDOR, idempotensi, konkurensi, SHA-256 checksum, validasi magic bytes, isolasi private storage, state machine queue, dan mitigasi log leakage.
- **Dokumentasi Teknis:**
  - `docs/implementasi-infor-arsip/08_AUDIT_AWAL_FASE_2.md`: Laporan audit kondisi awal.
  - `docs/implementasi-infor-arsip/09_LAPORAN_IMPLEMENTASI_FASE_2.md`: Laporan komprehensif implementasi Fase 2 dan resolusi arsitektur.

### Diubah (Changed)
- `app/Models/IssuanceAttempt.php`: Ditambahkan atribut `'id'` dan `'payload'` ke dalam `$fillable`, serta penambahan type casting `'payload' => 'array'`.
- `README.md`: Diperbarui dengan informasi arsitektur, status Fase 2, dan panduan pengujian.

---

## [Fase 1: Foundation & Skema Database] — 2026-11-23

### Ditambahkan (Added)
- Skema PostgreSQL untuk tabel: `integrated_applications`, `documents`, `issuance_attempts`, `verification_tokens`, dan `audit_logs`.
- Storage Service (`App\Services\StorageService`) untuk pengelolaan direktori private staging dan official archive.
- Suite pengujian fondasi `tests/Feature/Phase1FoundationTest.php` (14 test cases).
