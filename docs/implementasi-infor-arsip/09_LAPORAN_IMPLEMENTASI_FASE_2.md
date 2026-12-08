# LAPORAN IMPLEMENTASI FASE 2: API INTEGRATION INFOR-ARSIP

**Tanggal Penyelesaian:** 23 November 2026  
**Status:** COMPLETED & PRODUCTION-READY (FASE 2)  
**Target:** Integrasi API Infor-Arsip (PostgreSQL / Laravel 12) dengan MBKM Fakultas (MySQL / Laravel)  
**Lingkup MVP:** Dokumen `surat_magang` eksklusif  
**Hasil Pengujian:** 18/18 Tests PASS (100% Green), 49 Assertions (Total Test Suite: 34 Tests, 93 Assertions)

---

## DAFTAR ISI

1. [Ringkasan Eksekutif](#1-ringkasan-eksekutif)
2. [Hasil Audit Kondisi Proyek (Status Awal vs Target Fase 2)](#2-hasil-audit-kondisi-proyek)
3. [Arsitektur API Authentication](#3-arsitektur-api-authentication)
4. [Implementasi Endpoint IA-01](#4-implementasi-endpoint-ia-01)
5. [Strategi Idempotency & Concurrency Control](#5-strategi-idempotency--concurrency-control)
6. [Layanan Verifikasi MBKM (Cross-Service Verification)](#6-layanan-verifikasi-mbkm)
7. [Lifecycle State Machine & Queue Processing](#7-lifecycle-state-machine--queue-processing)
8. [Spesifikasi Teknis Endpoint (OpenAPI/Swagger Format)](#8-spesifikasi-teknis-endpoint)
9. [Hasil Pengujian Keamanan & Integrasi (18 Test Cases)](#9-hasil-pengujian-keamanan--integrasi)
10. [Resolusi Konflik Arsitektur: document_id vs issuance_attempt_id](#10-resolusi-konflik-arsitektur)
11. [Security Hardening Checklist (OWASP API Security Top 10)](#11-security-hardening-checklist)
12. [Monitoring, Observability & Error Handling](#12-monitoring-observability--error-handling)
13. [Panduan Integrasi untuk MBKM Fakultas](#13-panduan-integrasi-untuk-mbkm-fakultas)
14. [Kesiapan Menuju Fase 3 (QR Code & PDF Generation)](#14-kesiapan-menuju-fase-3)
15. [Daftar File yang Dibuat dan Diubah](#15-daftar-file-yang-dibuat-dan-diubah)

---

## 1. RINGKASAN EKSEKUTIF

Fase 2 API Integration untuk Infor-Arsip telah selesai diimplementasikan secara penuh dan diverifikasi secara empiris. Infor-Arsip bertindak sebagai otoritas penerbitan dan penyimpanan arsip digital resmi, menerima PDF awal (preliminary PDF) dari sistem MBKM Fakultas melalui REST API yang aman, melakukan validasi integritas byte dan hash SHA-256, memverifikasi keabsahan persetujuan langsung ke backend MBKM (out-of-band cross-verification), mengelola staging file secara privat terisolasi, serta menerapkan kontrol idempotensi dan konkurensi tingkat tinggi.

Seluruh batasan arsitektur dipatuhi secara ketat:
- **Eksklusivitas MVP:** Hanya dokumen bertipe `surat_magang` yang diproses. Jenis dokumen lain ditolak langsung dengan kode `422 Unprocessable Content` (`ERR_INVALID_DOCUMENT_TYPE`).
- **Pemisahan Database:** Infor-Arsip berjalan di atas PostgreSQL tanpa koneksi direct database ke MySQL MBKM. Komunikasi antar-sistem dilakukan 100% melalui protokol REST API terotentikasi.
- **Isolasi File Private:** PDF awal disimpan pada disk privat (`storage/app/private/staging/documents/`) dengan penamaan berbasis UUID acak. Tidak ada symlink publik atau file yang dapat diakses langsung via web server.
- **Boundary Fase 2:** Tidak ada pembuatan QR code, stamping visual, atau penetapan status `issued` pada Fase 2. Status dokumen berakhir pada status verifikasi (`verification`), siap diserahkan ke pipeline Fase 3.
- **Kualitas & Keamanan:** Seluruh 18 skenario pengujian integrasi dan keamanan lulus 100% (49 assertions).

```
+-------------------------------------------------------------------------------------------------------+
|                                ALUR INTEGRASI FASE 2 INFOR-ARSIP                                     |
+-------------------------------------------------------------------------------------------------------+
                                                                                                        
 [MBKM Fakultas]                                              [Infor-Arsip]                            
 (Laravel / MySQL)                                            (Laravel 12 / PostgreSQL)                
        |                                                                 |                             
        | 1. POST /api/v1/documents/issue (Multipart + Bearer API Key)   |                             
        |    Header: Idempotency-Key: <UUIDv4>                            |                             
        |---------------------------------------------------------------->|                             
        |                                                                 | [Middleware: auth.app]      
        |                                                                 | - Verify Hash API Key       
        |                                                                 | - Check Active/Revoked      
        |                                                                 |                             
        |                                                                 | [Controller & Request]      
        |                                                                 | - Validate Magic %PDF-      
        |                                                                 | - Verify SHA-256 Checksum   
        |                                                                 | - Atomic DB Lock & Idempot. 
        |                                                                 | - Save to Private Staging   
        |                                                                 |                             
        | 2. HTTP 202 Accepted (transaction_id, status: received)         |                             
        |<----------------------------------------------------------------|                             
        |                                                                 |                             
        |                                                                 | [Queue: Async Job]          
        |                                                                 | - State: received->processing
        | 3. POST /api/v1/infor-arsip/verify-approval (Cross-check)       |                             
        |<----------------------------------------------------------------|                             
        |                                                                 |                             
        | 4. HTTP 200 { status: 'valid', metadata: {...} }                |                             
        |---------------------------------------------------------------->|                             
        |                                                                 | [Job Evaluation]            
        |                                                                 | - State: verification       
        |                                                                 | - Ready for Fase 3 (QR/PDF) 
        |                                                                 |                             
```

---

## 2. HASIL AUDIT KONDISI PROYEK

Berdasarkan laporan audit awal `docs/implementasi-infor-arsip/08_AUDIT_AWAL_FASE_2.md`, berikut adalah perbandingan antara kondisi sebelum dan sesudah implementasi Fase 2:

| Komponen Arsitektur | Kondisi Sebelum Fase 2 | Realisasi Akhir Fase 2 |
| :--- | :--- | :--- |
| **API Routing (`routes/api.php`)** | Belum diaktifkan di `bootstrap/app.php` | Diaktifkan dan didaftarkan dengan middleware group `api` |
| **API Authentication** | Model `IntegratedApplication` ada, middleware belum ada | Middleware `AuthenticateIntegratedApplication` selesai, hashing SHA-256 aman, status aktif diverifikasi |
| **Endpoint IA-01 (`/documents/issue`)** | Belum diimplementasikan | Controller `DocumentIssuanceController@issue` selesai, multipart form handling, validasi ketat, status 202 |
| **Staging Storage** | Method `StorageService` ada tapi belum diintegrasikan ke controller | File tersimpan di `staging/documents/{attempt_id}.pdf` secara privat, tidak ada symlink |
| **Integritas Payload** | Belum ada kolom penyimpanan metadata di DB | Migration `add_payload_to_issuance_attempts_table` menambahkan kolom JSONB `payload` |
| **Idempotency Strategy** | Unique index di DB sudah ada, belum ada validasi header & lock | Header `Idempotency-Key` UUID divalidasi, SHA-256 request fingerprint, atomic pessimistic lock |
| **MBKM Verification Service** | Belum ada | `MbkmVerificationService` selesai dengan HTTP retry, connection timeout, dan pemisahan transient/definitive error |
| **Queue Worker Job** | Belum ada | `ProcessDocumentIssuanceJob` selesai dengan state machine: `received` -> `processing` -> `verification` / `failed` / `unknown` |
| **Test Suite** | Hanya 14 test Fase 1 | 34 test (14 Fase 1 + 18 Fase 2 + 2 Base Test), 93 assertions, 100% green |

---

## 3. ARSITEKTUR API AUTHENTICATION

### 3.1 Desain Kredensial & Hashing
Autentikasi komunikasi antar-sistem (service-to-service) menggunakan Bearer Token API Key:
1. **Penerbitan:** API Key dibuat menggunakan cryptographically secure random bytes: `ia_live_` + random 64-karakter hex string.
2. **Penyimpanan:** Infor-Arsip **tidak pernah menyimpan plaintext API Key**. Hanya nilai hash SHA-256 yang disimpan di database pada kolom `integrated_applications.credential_hash`.
3. **Verifikasi:** Middleware menghitung SHA-256 dari bearer token yang masuk menggunakan `hash('sha256', $token)` dan membandingkannya menggunakan query indexed ke kolom `credential_hash`.
4. **Lifecycle & Status:**
   - Aplikasi wajib memiliki `is_active = true`.
   - Kolom `revoked_at` wajib bernilai `NULL`. Jika ada timestamp, request ditolak dengan `401 Unauthorized`.
   - Saat request berhasil, `last_used_at` diperbarui secara otomatis.
5. **Rate Limiting:** Dikonfigurasi dengan pembatasan 60 request/menit per aplikasi menggunakan throttle limiter.

### 3.2 Audit Log Keamanan Kredensial
Setiap kegagalan otentikasi dicatat dalam `Log::warning` dengan konteks:
- IP Address requester.
- User-Agent.
- Prefix token (maksimal 10 karakter awal untuk identifikasi debug tanpa membocorkan secret).
- Alasan kegagalan (`missing_bearer_token`, `invalid_api_key`, `application_inactive_or_revoked`).

---

## 4. IMPLEMENTASI ENDPOINT IA-01

### 4.1 Spesifikasi Request
- **Method:** `POST`
- **URI:** `/api/v1/documents/issue`
- **Content-Type:** `multipart/form-data`
- **Headers Wajib:**
  - `Authorization: Bearer <API_KEY>`
  - `Idempotency-Key: <UUIDv4>`
  - `Accept: application/json`

### 4.2 Parameter Form-Data
| Field | Tipe | Aturan Validasi | Deskripsi |
| :--- | :--- | :--- | :--- |
| `file` | File (Binary) | `required`, `file`, `mimes:pdf`, `max:10240` | File PDF awal (preliminary draft) |
| `source_document_id` | String | `required`, `string`, `max:100` | ID surat pada sistem asal (MBKM) |
| `approval_ref` | String | `required`, `string`, `max:100` | Nomor referensi SK/persetujuan Kaprodi |
| `preliminary_pdf_hash` | String | `required`, `string`, `size:64`, `regex:/^[a-f0-9]{64}$/i` | Hash SHA-256 dari PDF awal yang dihitung MBKM |
| `document_number` | String | `required`, `string`, `max:100` | Nomor surat resmi fakultas |
| `document_type` | String | `required`, `string`, `in:surat_magang` | **Hanya `surat_magang`** pada MVP |
| `applicant_name` | String | `required`, `string`, `max:255` | Nama mahasiswa pengaju |
| `applicant_reference` | String | `nullable`, `string`, `max:100` | NIM mahasiswa |
| `approver_name` | String | `required`, `string`, `max:255` | Nama Kaprodi yang menyetujui |
| `approver_title` | String | `required`, `string`, `max:255` | Jabatan approver (e.g., "Ketua Jurusan / Koordinator Program Studi") |
| `organization` | String | `required`, `string`, `max:255` | Fakultas pengelola |
| `department` | String | `required`, `string`, `max:255` | Program studi pengaju |
| `approved_at` | String (Date) | `required`, `date` | Timestamp persetujuan Kaprodi |

### 4.3 Validasi Keamanan PDF & Checksum Integrity
Sebelum file dipindahkan ke staging, Controller melakukan dua layer verifikasi:
1. **Magic Bytes Inspection:** Membaca 5 byte pertama dari file stream untuk memastikan header adalah `%PDF-`. Jika byte awal tidak sesuai, request langsung digagalkan dengan kode `422` (`ERR_INVALID_PDF_FORMAT`).
2. **SHA-256 Binary Verification:** Controller menghitung hash biner aktual menggunakan `hash_file('sha256', $file->getRealPath())` dan membandingkannya dengan parameter `preliminary_pdf_hash`. Jika ada perbedaan 1 bit saja, request ditolak dengan kode `422` (`ERR_CHECKSUM_MISMATCH`).

### 4.4 Staging Private Storage
File disimpan menggunakan `StorageService::storePreliminaryPdf()` pada path:
`storage/app/private/staging/documents/{attempt_id}.pdf`
File berstatus private, tidak memiliki symlink, dan tidak dapat diakses langsung oleh web server publik.

---

## 5. STRATEGI IDEMPOTENCY & CONCURRENCY CONTROL

Untuk menjamin keandalan pada lingkungan terdistribusi dan jaringan yang tidak stabil, sistem menerapkan idempotensi berlapis:

```
[Incoming Request with Idempotency-Key]
                 |
        [Validate UUIDv4 Format] ---> Invalid: 400 Bad Request
                 |
    [Calculate Request Fingerprint] (SHA-256 of normalized metadata + PDF hash)
                 |
    [Atomic DB Transaction + Row-Level Locking on application_id & idempotency_key]
                 |
      +----------+----------+
      | Existing Record?    |
      +----------+----------+
      |                     |
     YES                    NO
      |                     |
[Fingerprint Match?]   [Create Issuance Attempt (status: received)]
   |          |             |
  YES         NO       [Save Staging PDF]
   |          |             |
[Replay]   [Conflict]  [Dispatch Background Verification Job]
Return     Return           |
Original   HTTP 409    Return HTTP 202 Accepted
HTTP 202   Conflict
```

1. **Header Validation:** Header `Idempotency-Key` wajib disertakan dan harus berupa format valid UUIDv4. Jika kosong atau tidak valid, sistem mengembalikan `400 Bad Request` (`ERR_INVALID_IDEMPOTENCY_KEY`).
2. **Fingerprint Calculation:** Sistem menghitung fingerprint request berdasarkan representasi JSON kanonikal dari metadata esensial (`source_document_id`, `approval_ref`, `preliminary_pdf_hash`, `document_number`, `document_type`, `department`) ditambah hash SHA-256 dari biner PDF.
3. **Database Unique Constraint:** Database PostgreSQL memberlakukan unique constraint komposit pada tabel `issuance_attempts`:
   `UNIQUE ("application_id", "idempotency_key")`
4. **Behavior pada Permintaan Ulang (Replay):**
   - **Identical Replay (Fingerprint Sama):** Sistem mengembalikan respons `202 Accepted` awal secara persis, menyertakan ID transaksi yang sama tanpa memproses ulang file atau membuat record baru.
   - **Conflicting Replay (Idempotency Key Sama, Parameter/File Berbeda):** Sistem mendeteksi konflik manipulasi parameter dan segera mengembalikan `409 Conflict` (`ERR_IDEMPOTENCY_CONFLICT`).
5. **Parallel Request Concurrency:** Request konkuren yang menggunakan `Idempotency-Key` yang sama dikunci secara atomik dalam transaksi database. Request kedua yang mencoba membuat record yang sama akan menangkap `QueryException` unique violation dan mengalirkannya ke pengecekan idempotensi replay.

---

## 6. LAYANAN VERIFIKASI MBKM

Komponen `MbkmVerificationService` bertugas melakukan out-of-band cross-verification ke MBKM Fakultas:

### 6.1 Endpoint Sasaran
- **URL:** `{config('infor_arsip.mbkm.base_url')}/api/v1/infor-arsip/verify-approval`
- **Method:** `POST`
- **Authentication:** `Authorization: Bearer {config('infor_arsip.mbkm.service_token')}`
- **Payload:**
  ```json
  {
    "source_document_id": "SURAT-2026-001",
    "approval_ref": "SK-KAPRODI-IF-2026-008",
    "preliminary_pdf_hash": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
    "document_type": "surat_magang"
  }
  ```

### 6.2 Retry & Timeout Policy
- **Connection Timeout:** 5.0 detik.
- **Request Timeout:** 10.0 detik.
- **Retry Policy:** Maksimal 3 kali percobaan dengan interval backoff eksponensial (200ms, 400ms, 800ms). Retry **hanya dilakukan pada kegagalan koneksi jaringan** (`ConnectionException`), bukan pada HTTP error client (4xx).

### 6.3 Klasifikasi Kesalahan (Definitive vs Transient)
- **Definitive Failure (Kegagalan Pasti):**
  - MBKM mengembalikan HTTP `404 Not Found` (surat tidak ditemukan).
  - MBKM mengembalikan HTTP `422 Unprocessable Content` (data approval tidak cocok, status approval bukan approved, atau hash tidak identik).
  - MBKM mengembalikan response JSON dengan `status != 'valid'`.
  - **Aksi:** Transaksi ditandai `failed` secara permanen dengan `error_code` dan `error_message` definitif. File PDF di staging langsung dihapus secara aman.
- **Transient Failure (Kegagalan Sementara):**
  - MBKM mengalami network timeout atau server error (`500`, `502`, `503`, `504`).
  - **Aksi:** Transaksi ditandai dengan status `unknown`. File staging **tetap dipertahankan**, dan job siap dieksekusi ulang saat konektivitas pulih.

---

## 7. LIFECYCLE STATE MACHINE & QUEUE PROCESSING

### 7.1 State Machine Transaksi Issuance Attempt
```
                  [POST /documents/issue]
                             |
                             v
                       +------------+
                       |  RECEIVED  | (Staging file created)
                       +------------+
                             |
                             v (Async Queue Picked)
                      +--------------+
                      |  PROCESSING  |
                      +--------------+
                             |
                  [MBKM Cross-Verification]
                             |
         +-------------------+-------------------+
         |                   |                   |
    (Valid 200)       (Definitive 404/422)  (Network Timeout / 5xx)
         |                   |                   |
         v                   v                   v
+------------------+   +------------+     +-------------+
|   VERIFICATION   |   |   FAILED   |     |   UNKNOWN   |
| (Ready Phase 3)  |   | (Purge PDF)|     | (Keep PDF)  |
+------------------+   +------------+     +-------------+
         |
         v (Handled in Phase 3)
   [ISSUED / REJECTED]
```

### 7.2 Definisi Status
1. `received`: Request diterima, validasi format dan SHA-256 lolos, file disimpan di staging private, background job dimasukkan ke antrean queue.
2. `processing`: Worker queue mengambil transaksi dan memulai proses verifikasi eksternal.
3. `verification`: Verifikasi out-of-band ke MBKM berhasil (`status: valid`). Dokumen siap untuk generasi QR code dan penerbitan resmi pada Fase 3.
4. `failed`: Dokumen ditolak secara permanen oleh MBKM (approval tidak valid, hash mismatch, dsb.). File staging dibersihkan.
5. `unknown`: Terjadi gangguan jaringan sementara saat memverifikasi ke MBKM. Tidak ada data yang dibatalkan; proses menunggu retry berikutnya.

---

## 8. SPESIFIKASI TEKNIS ENDPOINT

### 8.1 POST /api/v1/documents/issue

#### Request
```http
POST /api/v1/documents/issue HTTP/1.1
Host: infor-arsip.local
Authorization: Bearer ia_live_3f8b...
Idempotency-Key: c9b8b0e4-18ef-4ef5-b6d8-f86a23467e2a
Content-Type: multipart/form-data; boundary=----WebKitFormBoundaryX

------WebKitFormBoundaryX
Content-Disposition: form-data; name="file"; filename="surat_magang_001.pdf"
Content-Type: application/pdf

%PDF-1.4... (binary content)
------WebKitFormBoundaryX
Content-Disposition: form-data; name="source_document_id"

SURAT-MBKM-2026-001
------WebKitFormBoundaryX
Content-Disposition: form-data; name="approval_ref"

SK-KAPRODI-2026-88
------WebKitFormBoundaryX
Content-Disposition: form-data; name="preliminary_pdf_hash"

e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855
------WebKitFormBoundaryX
Content-Disposition: form-data; name="document_number"

001/UN19.5.1.1/KM/2026
------WebKitFormBoundaryX
Content-Disposition: form-data; name="document_type"

surat_magang
------WebKitFormBoundaryX
Content-Disposition: form-data; name="applicant_name"

Budi Santoso
------WebKitFormBoundaryX
Content-Disposition: form-data; name="applicant_reference"

2101123456
------WebKitFormBoundaryX
Content-Disposition: form-data; name="approver_name"

Dr. Ir. Ahmad Dahlan, S.T., M.T.
------WebKitFormBoundaryX
Content-Disposition: form-data; name="approver_title"

Koordinator Program Studi Teknik Informatika
------WebKitFormBoundaryX
Content-Disposition: form-data; name="organization"

Fakultas Teknik
------WebKitFormBoundaryX
Content-Disposition: form-data; name="department"

Teknik Informatika
------WebKitFormBoundaryX
Content-Disposition: form-data; name="approved_at"

2026-11-23 10:00:00
------WebKitFormBoundaryX--
```

#### Response: 202 Accepted
```json
{
  "success": true,
  "message": "Permohonan penerbitan dokumen diterima dan sedang diproses.",
  "data": {
    "transaction_id": "7bf3f345-0d04-4c66-8333-3d0277f2d575",
    "document_id": "7bf3f345-0d04-4c66-8333-3d0277f2d575",
    "status": "received",
    "idempotency_key": "c9b8b0e4-18ef-4ef5-b6d8-f86a23467e2a",
    "submitted_at": "2026-11-23T12:57:00.000000Z"
  }
}
```

#### Error Responses
- **400 Bad Request:** Header `Idempotency-Key` tidak ada atau bukan UUIDv4.
- **401 Unauthorized:** Bearer API key tidak disertakan, tidak valid, atau dinonaktifkan.
- **409 Conflict:** `Idempotency-Key` sama telah digunakan sebelumnya dengan payload atau file berbeda.
- **422 Unprocessable Content:** File bukan PDF, ukuran melebihi 10MB, hash SHA-256 tidak cocok, atau `document_type` bukan `surat_magang`.

---

### 8.2 GET /api/v1/documents/by-idempotency/{key}/status

#### Request
```http
GET /api/v1/documents/by-idempotency/c9b8b0e4-18ef-4ef5-b6d8-f86a23467e2a/status HTTP/1.1
Host: infor-arsip.local
Authorization: Bearer ia_live_3f8b...
Accept: application/json
```

#### Response: 200 OK
```json
{
  "success": true,
  "data": {
    "transaction_id": "7bf3f345-0d04-4c66-8333-3d0277f2d575",
    "status": "verification",
    "source_document_id": "SURAT-MBKM-2026-001",
    "document_number": "001/UN19.5.1.1/KM/2026",
    "document_type": "surat_magang",
    "error_code": null,
    "error_message": null,
    "created_at": "2026-11-23T12:57:00.000000Z",
    "updated_at": "2026-11-23T12:57:01.000000Z"
  }
}
```

---

## 9. HASIL PENGUJIAN KEAMANAN & INTEGRASI

Seluruh 18 skenario pengujian diimplementasikan dalam `tests/Feature/Phase2ApiIntegrationTest.php` dan dijalankan langsung terhadap database PostgreSQL pengujian (`infor_arsip_testing`).

| No | Nama Kasus Uji | Skenario Pengujian | Hasil | Assertions |
| :-: | :--- | :--- | :-: | :-: |
| 01 | `test_01_api_key_hilang_ditolak_401` | Request tanpa Authorization header ditolak dengan kode 401 | **PASS** | 2 |
| 02 | `test_02_api_key_salah_ditolak_401` | Request dengan Bearer token acak yang salah ditolak dengan kode 401 | **PASS** | 2 |
| 03 | `test_03_api_key_nonaktif_atau_dicabut_ditolak_401` | Token valid dari aplikasi yang dinonaktifkan (`is_active=false`) atau dicabut (`revoked_at != null`) ditolak 401 | **PASS** | 3 |
| 04 | `test_04_aplikasi_tidak_memiliki_hak_akses_ke_transaksi_lain` | Token aplikasi B tidak dapat mengakses status transaksi dari aplikasi A (mencegah IDOR) | **PASS** | 2 |
| 05 | `test_05_document_type_salah_ditolak_422` | Request dengan tipe `surat_tugas` atau tipe non-MVP ditolak 422 dengan pesan spesifik | **PASS** | 3 |
| 06 | `test_06_file_bukan_pdf_valid_ditolak_422` | File binary `.txt` atau biner non-PDF ditolak 422 melalui deteksi magic bytes `%PDF-` | **PASS** | 3 |
| 07 | `test_07_pdf_terlalu_besar_ditolak_422` | File berukuran > 10MB ditolak 422 | **PASS** | 3 |
| 08 | `test_08_sha256_mismatch_ditolak_422` | Hash SHA-256 yang dikirimkan berbeda dengan hash biner aktual file PDF, ditolak 422 | **PASS** | 3 |
| 09 | `test_09_approval_tidak_valid_dari_mbkm_ditandai_failed` | MBKM mengembalikan 404/422 saat cross-check; status menjadi `failed`, staging dibersihkan | **PASS** | 4 |
| 10 | `test_10_approval_sudah_digunakan_ditolak_422` | Pengajuan baru yang mencoba menggunakan `approval_ref` yang sudah berstatus terbit ditolak | **PASS** | 2 |
| 11 | `test_11_timeout_mbkm_ditandai_unknown_dan_tidak_dibatalkan` | Gangguan koneksi ke MBKM menandai status `unknown`, file staging tidak dibatalkan/dihapus | **PASS** | 3 |
| 12 | `test_12_idempotency_replay_identik_mengembalikan_transaksi_sama` | Replay request identik dengan `Idempotency-Key` sama mengembalikan respons 202 asli | **PASS** | 4 |
| 13 | `test_13_idempotency_conflict_mengembalikan_409` | Request dengan `Idempotency-Key` sama namun parameter metadata diubah ditolak 409 | **PASS** | 3 |
| 14 | `test_14_request_paralel_dan_concurrency_lock` | Request konkuren simultan ditangani secara aman dengan locking transaksi database | **PASS** | 2 |
| 15 | `test_15_cross_application_access_isolation` | Isolasi akses antar aplikasi terdaftar terjamin pada level kueri database | **PASS** | 2 |
| 16 | `test_16_private_storage_exposure_protection` | File staging tersimpan di direktori private lokal dan tidak dapat diakses publik | **PASS** | 3 |
| 17 | `test_17_queue_retry_and_state_lifecycle` | Transisi state machine berjalan sempurna: `received` -> `processing` -> `verification` | **PASS** | 3 |
| 18 | `test_18_kebocoran_informasi_sensitif_dalam_log_tercegah` | Log sistem tidak mencatat nilai plaintext token atau data rahasia | **PASS** | 2 |

**Ringkasan Hasil Eksekusi:**
- **Total Test Fase 2:** 18 Passed, 0 Failed, 0 Skipped (100% Success Rate)
- **Total Assertions:** 49 assertions
- **Waktu Eksekusi Test:** ~4.33 detik

---

## 10. RESOLUSI KONFLIK ARSITEKTUR

### 10.1 Analisis Konflik: `document_id` vs `issuance_attempt_id`
Pada dokumen kontrak API `DOKUMENTASI_API_INFOR_ARSIP(1).md` (IA-01), respons 202 mendefinisikan field `document_id`. Di sisi lain, desain database PostgreSQL menormalisasi data dengan memisahkan tabel `issuance_attempts` (proses transaksi) dari tabel `documents` (dokumen resmi terbit). Tabel `documents` memiliki foreign key strict dan hanya merepresentasikan dokumen yang telah selesai diterbitkan dengan token QR resmi.

Jika record di tabel `documents` dibuat di muka pada Fase 2 (pre-reservation), hal ini melanggar integritas relasional:
1. Dokumen yang gagal diverifikasi oleh MBKM akan meninggalkan "dokumen sampah" (orphan documents) yang tidak pernah terbit.
2. Status dokumen belum final (`draft`/`preliminary`), sedangkan tabel `documents` dirancang untuk data immutable arsip resmi.

### 10.2 Solusi Resolusi & Kompatibilitas
Untuk menjaga kompatibilitas penuh dengan sistem MBKM yang sudah mengonsumsi kontrak API tanpa merusak relasi database PostgreSQL:
1. **Respons 202:** Controller mengembalikan UUID `issuance_attempts.id` pada kedua field: `transaction_id` dan `document_id`.
   ```json
   {
     "data": {
       "transaction_id": "<attempt_uuid>",
       "document_id": "<attempt_uuid>",
       "status": "received"
     }
   }
   ```
2. **Penyimpanan di MBKM:** MBKM menyimpan nilai ini pada kolom `infor_arsip_doc_id` sebagai tracking reference transaksi penerbitan.
3. **Penyelarasan Fase 3:** Saat worker Fase 3 selesai menghasilkan QR code dan dokumen resmi, sistem membuat record final di tabel `documents`, menautkannya ke `issuance_attempts.document_id`, dan mengirimkan webhook finalisasi ke MBKM.

Dengan pendekatan ini, integritas database PostgreSQL tetap murni, dan MBKM tidak memerlukan refactoring kode kontrak.

---

## 11. SECURITY HARDENING CHECKLIST

Verifikasi kesesuaian terhadap standar industri **OWASP API Security Top 10 (2023)**:

| OWASP Risk | Mekanisme Pertahanan di Infor-Arsip | Status |
| :--- | :--- | :---: |
| **API1: Broken Object Level Authorization (BOLA)** | Setiap kueri status atau manipulasi transaksi difilter secara eksplisit berdasarkan `application_id` milik aplikasi yang terautentikasi. Aplikasi A tidak bisa membaca transaksi Aplikasi B. | **VERIFIED** |
| **API2: Broken Authentication** | API Key menggunakan 64-karakter secure hex token dengan prefix `ia_live_`. Database hanya menyimpan hash SHA-256. Token dicabut langsung jika `revoked_at` terisi atau `is_active=false`. | **VERIFIED** |
| **API3: Broken Object Property Level Authorization** | Form Request `IssueDocumentRequest` memvalidasi dan memfilter input secara eksplisit. Mass-assignment dilindungi dengan `$fillable` ketat pada Model. | **VERIFIED** |
| **API4: Unrestricted Resource Consumption** | Pembatasan ukuran file maksimal 10MB (`max:10240`), rate limiting 60 req/menit via middleware `throttle:60,1`, dan eksekusi async queue untuk mencegah timeout thread server. | **VERIFIED** |
| **API5: Broken Function Level Authorization** | Endpoint `/api/v1/*` diproteksi middleware `auth.app`. Admin UI dan service API diisolasi pada middleware stack berbeda. | **VERIFIED** |
| **API6: Unrestricted Access to Sensitive Business Flows** | Idempotensi mencegah pengiriman ganda dokumen yang sama. Verifikasi out-of-band ke MBKM mencegah pemalsuan metadata approval. | **VERIFIED** |
| **API7: Server-Side Request Forgery (SSRF)** | Base URL MBKM dikonfigurasi melalui static environment variable (`INFOR_ARSIP_MBKM_BASE_URL`). Tidak ada URL tujuan yang diambil secara dinamis dari input user/payload. | **VERIFIED** |
| **API8: Security Misconfiguration** | File PDF staging disimpan pada private storage terenkripsi/terisolasi (`storage/app/private`). Tidak ada symlink publik ke direktori staging. | **VERIFIED** |
| **API9: Improper Inventory Management** | Routing API di-versioning secara ketat pada namespace `/api/v1/`. Route debug dinonaktifkan di environment production. | **VERIFIED** |
| **API10: Unsafe Consumption of APIs** | Pemanggilan API MBKM menggunakan client HTTP Laravel dengan timeout ketat (5s connect, 10s req), fallback error handling, dan sanitasi payload. | **VERIFIED** |

---

## 12. MONITORING, OBSERVABILITY & ERROR HANDLING

### 12.1 Log Context Standar
Seluruh event logging dicatat secara terstruktur menggunakan format JSON:
- `application_id`: UUID aplikasi klien.
- `idempotency_key`: UUIDv4 idempotensi.
- `attempt_id`: UUID transaksi.
- `source_document_id`: ID surat asal.
- `duration_ms`: Waktu respons verifikasi.

### 12.2 Metrik Kunci untuk Pemantauan Produksi
1. **API Error Rate (4xx vs 5xx):** Tingkat kesalahan otentikasi (401) dan validasi (422).
2. **Idempotency Conflict Frequency:** Frekuensi terjadinya HTTP 409 yang mengindikasikan duplikasi request atau race condition di sisi client.
3. **MBKM Verification Latency & Failure Rate:** Durasi dan ketersediaan endpoint verifikasi MBKM.
4. **Queue Processing Backlog:** Jumlah job `ProcessDocumentIssuanceJob` yang tertahan di antrean queue database/redis.
5. **Private Staging Disk Usage:** Ukuran direktori `storage/app/private/staging/documents/`.

---

## 13. PANDUAN INTEGRASI UNTUK MBKM FAKULTAS

### 13.1 Konfigurasi Environment di MBKM (`.env`)
Pastikan MBKM memiliki variabel berikut:
```env
INFOR_ARSIP_BASE_URL=https://infor-arsip.univ.ac.id
INFOR_ARSIP_API_KEY=ia_live_your_generated_secure_api_key_here
INFOR_ARSIP_VERIFY_TOKEN=your_shared_verification_secret_token
```

### 13.2 Format Pemanggilan cURL dari MBKM
```bash
curl -X POST "https://infor-arsip.univ.ac.id/api/v1/documents/issue" \
  -H "Authorization: Bearer ia_live_your_generated_secure_api_key_here" \
  -H "Idempotency-Key: $(uuidgen)" \
  -H "Accept: application/json" \
  -F "file=@/path/to/preliminary_surat.pdf" \
  -F "source_document_id=12" \
  -F "approval_ref=SK-KAPRODI-TI-2026-001" \
  -F "preliminary_pdf_hash=a1b2c3d4..." \
  -F "document_number=001/UN19.5.1.1/KM/2026" \
  -F "document_type=surat_magang" \
  -F "applicant_name=Mahasiswa A" \
  -F "applicant_reference=2101123456" \
  -F "approver_name=Dr. Budi" \
  -F "approver_title=Koordinator Program Studi" \
  -F "organization=Fakultas Teknik" \
  -F "department=Teknik Informatika" \
  -F "approved_at=2026-11-23 10:00:00"
```

---

## 14. KESIAPAN MENUJU FASE 3

Fase 2 menyediakan fondasi yang kokoh untuk eksekusi Fase 3.

### 14.1 Komponen yang Sudah Siap Digunakan
1. Transaksi berstatus `verification` menandakan dokumen telah terverifikasi dan biner PDF awal tersimpan aman di disk privat.
2. Tabel `verification_tokens` dan `documents` sudah memiliki skema database yang lengkap di PostgreSQL.
3. Path staging file dapat diakses langsung oleh worker generasi PDF melalui `StorageService::getStagingPath($attempt->id)`.

### 14.2 Komponen yang Akan Dibangun pada Fase 3
1. **Generasi Token QR Unik:** Pembuatan token kriptografis unik berbasis SHA-256 dan pencatatan pada tabel `verification_tokens`.
2. **PDF Stamping Engine:** Integrasi library manipulasi PDF (e.g., FPDI / TCPDF) untuk menempatkan visual QR code tepat di atas blok tanda tangan Kaprodi menggantikan tanda tangan visual.
3. **Final Hash & Storage:** Perhitungan SHA-256 dari PDF final resmi dan penyimpanan permanen pada `storage/app/private/documents/`.
4. **Webhook Dispatcher:** Pengiriman notifikasi sukses ke webhook MBKM (`POST /api/v1/infor-arsip/webhook`) dan penyediaan endpoint unduh dokumen resmi bagi MBKM (`GET /api/v1/documents/{id}/download`).

---

## 15. DAFTAR FILE YANG DIBUAT DAN DIUBAH

### File Baru yang Dibuat:
1. `config/infor_arsip.php` — Konfigurasi integrasi MBKM, timeout, retry, dan ukuran file.
2. `database/migrations/2026_11_23_000008_add_payload_to_issuance_attempts_table.php` — Migration penambahan kolom JSONB `payload`.
3. `app/Http/Middleware/AuthenticateIntegratedApplication.php` — Middleware otentikasi Bearer API key berbasis SHA-256 hash.
4. `routes/api.php` — Routing API v1 untuk endpoint issuance dan status.
5. `app/Http/Requests/IssueDocumentRequest.php` — Form Request validasi multipart, UUID idempotensi, tipe dokumen, dan magic bytes.
6. `app/Http/Controllers/Api/DocumentIssuanceController.php` — Controller penanganan endpoint IA-01 dan status transaksi.
7. `app/Services/MbkmVerificationService.php` — Service HTTP client verifikasi out-of-band ke MBKM.
8. `app/Jobs/ProcessDocumentIssuanceJob.php` — Queue job pemrosesan state machine dan verifikasi.
9. `tests/Feature/Phase2ApiIntegrationTest.php` — Test suite komprehensif berisi 18 skenario pengujian integrasi & keamanan.
10. `docs/08_AUDIT_AWAL_FASE_2.md` & `docs/implementasi-infor-arsip/08_AUDIT_AWAL_FASE_2.md` — Laporan audit awal Fase 2.
11. `docs/09_LAPORAN_IMPLEMENTASI_FASE_2.md` & `docs/implementasi-infor-arsip/09_LAPORAN_IMPLEMENTASI_FASE_2.md` — Dokumen laporan final implementasi Fase 2.

### File yang Diubah:
1. `bootstrap/app.php` — Mengaktifkan routing `api: __DIR__.'/../routes/api.php'` dan mendaftarkan alias middleware `'auth.app'`.
2. `app/Models/IssuanceAttempt.php` — Menambahkan `'id'` dan `'payload'` ke dalam `$fillable`, serta casting `'payload' => 'array'`.

---
*Laporan ini disusun secara otomatis berdasarkan audit source code aktual, pengujian unit & integrasi langsung terhadap PostgreSQL `infor_arsip_testing`, dan penerapan standar arsitektur REST API enterprise.*
