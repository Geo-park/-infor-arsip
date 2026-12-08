# Infor-Arsip

Infor-Arsip adalah sistem backend otoritas penerbitan, pengesahan, dan penyimpanan arsip digital resmi berbasis **Laravel 12** dan **PostgreSQL**, yang terintegrasi secara aman dengan sistem akademik seperti **MBKM Fakultas**.

---

## Arsitektur & Teknologi

- **Framework:** Laravel 12.x
- **Bahasa:** PHP 8.2+
- **Database:** PostgreSQL 15+ (Pemisahan database ketat; MBKM menggunakan MySQL, Infor-Arsip menggunakan PostgreSQL)
- **Kredensial Antar-Sistem:** Bearer API Key (tersimpan sebagai hash SHA-256)
- **Penyimpanan Berkas:** Local Private Storage (`storage/app/private/`) dengan penamaan acak berbasis UUID
- **Validasi Integritas:** SHA-256 Binary Hash & Magic Bytes `%PDF-`
- **Kontrol Konkurensi:** Idempotensi berbasis header `Idempotency-Key` (UUIDv4) dan database unique composite locking

---

## Status Fase Pengembangan

- [x] **Fase 1 — Fondasi & Skema Database** (14 Tests Passed, 44 Assertions)
  - Skema PostgreSQL terisolasi (`documents`, `issuance_attempts`, `verification_tokens`, `integrated_applications`, `audit_logs`).
  - Strict Foreign Key constraints, UUID Primary Keys, dan enkripsi kredensial.
- [x] **Fase 2 — Integrasi API Service-to-Service** (18 Tests Passed, 49 Assertions)
  - Endpoint `POST /api/v1/documents/issue` (IA-01) menerima preliminary PDF `surat_magang` dan merespons `202 Accepted`.
  - Endpoint `GET /api/v1/documents/by-idempotency/{key}/status` untuk pelacakan transaksi.
  - Verifikasi silang out-of-band ke MBKM (`POST /api/v1/infor-arsip/verify-approval`).
  - Manajemen state machine antrean queue: `received` -> `processing` -> `verification` / `failed` / `unknown`.
- [ ] **Fase 3 — Generasi QR Code & Stamping PDF Final** (Next Stage)
  - Pengesahan digital QR code menggantikan tanda tangan visual Kaprodi.
  - Penyimpanan PDF resmi dan pengiriman notifikasi Webhook.

---

## Dokumentasi Teknis

Dokumentasi arsitektur dan implementasi tersimpan pada direktori `docs/implementasi-infor-arsip/`:
- [`01_AUDIT_FONDASI.md`](docs/implementasi-infor-arsip/01_AUDIT_FONDASI.md) — Audit fondasi sistem awal.
- [`02_CHANGELOG.md`](docs/implementasi-infor-arsip/02_CHANGELOG.md) — Riwayat perubahan fondasi Fase 1.
- [`03_HASIL_TESTING.md`](docs/implementasi-infor-arsip/03_HASIL_TESTING.md) — Hasil pengujian unit Fase 1.
- [`04_KONTRAK_API.md`](docs/implementasi-infor-arsip/04_KONTRAK_API.md) — Spesifikasi kontrak integrasi API.
- [`05_STATUS_IMPLEMENTASI.md`](docs/implementasi-infor-arsip/05_STATUS_IMPLEMENTASI.md) — Status kesiapan modul.
- [`06_ERD_DATABASE.md`](docs/implementasi-infor-arsip/06_ERD_DATABASE.md) — Rancangan skema dan relasi PostgreSQL.
- [`08_AUDIT_AWAL_FASE_2.md`](docs/implementasi-infor-arsip/08_AUDIT_AWAL_FASE_2.md) — Laporan audit kesiapan Fase 2.
- [`09_LAPORAN_IMPLEMENTASI_FASE_2.md`](docs/implementasi-infor-arsip/09_LAPORAN_IMPLEMENTASI_FASE_2.md) — Laporan komprehensif implementasi dan hasil testing Fase 2.

---

## Menjalankan Pengujian

Jalankan rangkaian pengujian otomatis menggunakan PHPUnit/Pest:
```bash
# Menjalankan seluruh test suite
php artisan test

# Menjalankan pengujian khusus Fase 2
php artisan test --filter=Phase2ApiIntegrationTest
```
Semua 34 pengujian (93 assertions) dirancang terisolasi tanpa memerlukan dependensi external live server.
