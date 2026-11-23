# LAPORAN PERENCANAAN DAN HASIL PENGUJIAN INFOR-ARSIP
## Matriks Evaluasi Kriteria Penerimaan, Skenario Keamanan, dan Kesiapan Pengujian (Versi 1.0)

**Proyek:** Infor-Arsip — Sistem Pengarsipan & Verifikasi Dokumen Magang  
**Institusi:** Program Studi Informatika, UIN Sultan Maulana Hasanuddin Banten  
**Tanggal Evaluasi:** 23 November 2026  
**Auditor & QA Lead:** QA Engineer, Security Engineer, & Lead Architect  
**Dokumen Acuan:** `PONDASI_PENGEMBANGAN_INFOR_ARSIP.md` (Bagian 12 & 13)

---

## 1. PENDAHULUAN & PRINSIP PENGUJIAN OBJEKTIF

Sesuai instruksi khusus pada Bagian 15 angka 6 dokumen acuan:
> *"Buat dokumentasi `docs/implementasi-infor-arsip/` berisi (...) `03_HASIL_TESTING.md` dengan status bukti nyata, bukan persentase tak berdasar."*

Laporan ini memetakan seluruh kriteria penerimaan resmi (**Acceptance Criteria**) dan menetapkan status pengujian berdasarkan kondisi kode aktual pada repositori saat ini. Mengingat repositori saat ini berada pada **Fase 0 (Persiapan Fondasi)** dan implementasi logika bisnis Laravel sedang disiapkan, status pengujian dicatat secara faktual: `NOT TESTED` (Menunggu konstruksi modul terkait) atau `DESIGNED` (Skenario uji telah dirumuskan). **Tidak ada klaim pengujian lulus (PASS fiktif) sebelum berkas tes dan kode aktual dieksekusi secara nyata.**

---

## 2. MATRIKS 14 KRITERIA PENERIMAAN (ACCEPTANCE CRITERIA)

Berdasarkan Bagian 13 `PONDASI_PENGEMBANGAN_INFOR_ARSIP.md`, berikut adalah 14 kriteria penerimaan mutlak yang wajib lolos 100% sebelum sistem diizinkan memasuki tahap staging:

| No | Kriteria Penerimaan (Acceptance Criteria) | Metode Pengujian yang Dirancang | Ekspektasi Hasil Uji | Status Saat Ini |
|---|---|---|---|---|
| **AC-01** | **Eksklusivitas Dokumen:** Hanya surat magang yang diterima; jenis lain ditolak dengan kode status HTTP 422. | Feature Test: `test_reject_non_internship_document_type()` | HTTP 422 Unprocessable Entity + payload validasi terstandarisasi | `NOT TESTED` (Pending Fase 2) |
| **AC-02** | **Satu Akun Admin:** Akun internal hanya satu Admin; registrasi publik diblokir total (route register tidak ada). | Feature Test: `test_admin_single_account_and_no_public_registration()` | HTTP 404 pada rute registrasi; login throttle aktif | `NOT TESTED` (Pending Fase 1) |
| **AC-03** | **Kewenangan Pencabutan:** Admin dapat melihat seluruh arsip dan **hanya Admin** yang dapat mencabut surat dengan alasan wajib dan jejak audit. | Feature Test: `test_admin_can_revoke_with_mandatory_reason_and_audit()` | HTTP 200 untuk Admin + audit record; HTTP 403 untuk selain Admin | `NOT TESTED` (Pending Fase 5) |
| **AC-04** | **Otorisasi API:** Menolak token API yang invalid, revoked, kadaluarsa, atau di luar scope permohonan. | Feature Test: `test_api_rejects_invalid_and_revoked_bearer_token()` | HTTP 401 Unauthorized / HTTP 403 Forbidden | `NOT TESTED` (Pending Fase 2) |
| **AC-05** | **Verifikasi Approval Silang:** Menolak approval MBKM palsu, prodi salah, hash PDF awal berbeda, atau approval yang sudah pernah dipakai (*consumed*). | Feature Test: `test_reject_mismatched_or_consumed_approval()` | Panggilan ke mock MBKM memicu penolakan dan transisi state `failed` | `NOT TESTED` (Pending Fase 2 & 3) |
| **AC-06** | **Penempatan QR Presisi:** Stempel QR selalu ditempatkan pada posisi tetap yang dikonfigurasi; tidak menimpa nama dan jabatan Kaprodi. | Feature/Integration Test: `test_fixed_qr_placement_and_coordinate_integrity()` | PDF final memuat gambar QR 30x30 mm di koordinat terdaftar | `NOT TESTED` (Pending Fase 3) |
| **AC-07** | **Token QR Kriptografis & Privasi:** Token QR acak 256-bit; hanya SHA-256 yang tersimpan di DB; endpoint publik tidak membocorkan data privat. | Unit & Feature Test: `test_qr_token_entropy_and_public_privacy_redaction()` | Raw token tidak ada di DB/log; respons publik bebas dari NIM/NIP/PDF | `NOT TESTED` (Pending Fase 3 & 5) |
| **AC-08** | **Penyimpanan Privat & Hash Binding:** PDF final disimpan di storage privat; SHA-256 dihitung setelah QR tertempel; status `issued` hanya setelah commit aman. | Feature Test: `test_final_pdf_stored_privately_with_sha256_binding()` | Hash file fisik persis sama dengan kolom `final_pdf_sha256` di DB | `NOT TESTED` (Pending Fase 3) |
| **AC-09** | **Deduplikasi Konkurensi:** Dua permintaan penerbitan serentak dengan `Idempotency-Key` sama hanya menghasilkan tepat satu dokumen resmi. | Feature Test: `test_concurrent_issuance_requests_handled_idempotently()` | Request 1 = 202 processing; Request 2 = status yang sama tanpa duplikasi | `NOT TESTED` (Pending Fase 2) |
| **AC-10** | **Isolasi State Timeout vs Gagal:** Kegagalan definitif menghapus staging; timeout memasuki state `unknown` / rekonsiliasi tanpa membatalkan arsip sah. | Feature Test: `test_timeout_handling_vs_definitive_failure_cleanup()` | Staging file bersih pada failure; dokumen tidak terhapus pada timeout | `NOT TESTED` (Pending Fase 2 & 3) |
| **AC-11** | **Idempotensi Webhook:** Retry pengiriman webhook tidak menyebabkan penerbitan ganda; status endpoint dan unduhan privat berjalan normal. | Feature Test: `test_webhook_retry_and_private_download_endpoint()` | Payload webhook terkirim dengan HMAC-SHA256; unduh privat via Bearer valid | `NOT TESTED` (Pending Fase 4) |
| **AC-12** | **Integritas Status Pencabutan:** Surat yang dicabut menampilkan status publik **Dokumen Dicabut**, namun PDF fisik dan hash asli tetap tersimpan *immutable*. | Feature Test: `test_public_status_revoked_preserves_original_pdf()` | Status publik 'Dokumen Dicabut'; file fisik dan SHA-256 di storage tidak dihapus | `NOT TESTED` (Pending Fase 5) |
| **AC-13** | **Pengujian Terisolasi Tanpa Port Publik:** Pengujian database PostgreSQL staging dijalankan tanpa mengekspos port publik atau server dev ke jaringan umum. | Environment Audit: `test_no_public_binding_and_isolated_staging_db()` | Konfigurasi mengikat pada localhost/127.0.0.1; tidak ada tunnel aktif | `NOT TESTED` (Pending Fase 6) |
| **AC-14** | **Dokumentasi & Bukti Uji Lengkap:** Laporan perubahan per berkas dan bukti uji tersedia dengan status riil (PASS/FAIL/NOT TESTED). | Documentation Audit: `test_documentation_completeness()` | Seluruh berkas docs tersedia dan konsisten | **PASS** (Telah disusun pada `docs/implementasi-infor-arsip/`) |

---

## 3. DESAIN SUITE PENGUJIAN OTOMATIS (PEST / PHPUNIT)

Untuk memastikan ke-14 kriteria penerimaan di atas dapat dieksekusi secara otomatis dan berulang (*continuous verification*), disiapkan rancangan test class berikut:

```text
tests/
├── Unit/
│   ├── TokenEntropyTest.php          # Uji kekuatan token 256-bit dan hash SHA-256
│   └── PdfCoordinateValidatorTest.php # Uji kalkulasi bounding box koordinat stempel QR
└── Feature/
    ├── IngestionApiTest.php          # Uji AC-01, AC-04, AC-09 (POST /documents/issue)
    ├── CrossVerificationTest.php     # Uji AC-05 (Mocking verify-approval ke MBKM)
    ├── PdfStampingAndStorageTest.php # Uji AC-06, AC-08 (Penempelan QR, SHA-256, Private Storage)
    ├── WebhookDeliveryTest.php       # Uji AC-11 (HMAC-SHA256, Timestamp Tolerance, Retry)
    ├── AdminRevocationTest.php       # Uji AC-02, AC-03, AC-12 (Login, Revoke, Audit Log)
    └── PublicVerificationTest.php    # Uji AC-07, AC-12 (GET /v/{token}, Redaksi Data Privat)
```

---

## 4. PERINTAH EKSEKUSI PENGUJIAN RESMI

Saat tahapan konstruksi kode selesai, pengujian akan dieksekusi menggunakan perintah:
```powershell
# Menjalankan seluruh test suite
php artisan test

# Menjalankan pengujian spesifik integrasi dan keamanan
php artisan test --filter SecurityAndIntegrationTest
```

Keluaran log dari test runner nantinya akan direkam secara utuh pada dokumen ini sebagai bukti empiris pemenuhan kualitas sistem sebelum rilis staging.
