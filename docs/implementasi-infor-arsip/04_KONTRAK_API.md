# SPESIFIKASI KONTRAK API & INTEROPERABILITAS SISTEM
## Infor-Arsip (PostgreSQL) – MBKM Fakultas (MySQL) (Versi 1.0)

**Tanggal Berlaku:** 23 November 2026  
**Status Kontrak:** Final Standardized Contract for MVP Implementation  
**Tipe Komunikasi:** REST API over HTTPS & Signed Webhook Callbacks  
**Sistem Terlibat:**  
1. **Infor-Arsip** (Penerbit QR, Verifikator Publik, Pemilik Otoritatif Arsip Final)  
2. **MBKM Fakultas** (Sumber Pengajuan Mahasiswa, Pengesah Kaprodi, Distributor Unduhan Mahasiswa)

---

## 1. PRINSIP UMUM & KEAMANAN ANTARSISTEM

1. **Jalur Resmi API:** Seluruh komunikasi antarmesin menggunakan namespace versi `/api/v1/`. Tidak ada penggunaan endpoint legacy tanpa otorisasi tertulis.
2. **Autentikasi Dua Arah:**
   - Panggilan dari MBKM ke Infor-Arsip menggunakan header: `Authorization: Bearer <INFOR_ARSIP_API_KEY>`.
   - Panggilan dari Infor-Arsip ke backend MBKM menggunakan header: `Authorization: Bearer <MBKM_SERVICE_TOKEN>`.
3. **Pencegahan Replay & Duplikasi:**
   - Setiap transaksi pengajuan dokumen wajib menyertakan UUIDv4 pada header `Idempotency-Key`.
   - Setiap pengiriman webhook ditandatangani dengan HMAC-SHA256 (`X-Infor-Arsip-Signature`) dan waktu pengiriman (`X-Infor-Arsip-Timestamp`) dengan toleransi waktu maksimal ±300 detik.
4. **Proteksi Anti-SSRF:** MBKM dilarang menerima dan mengikuti redirect URL arbitrer dari webhook. Seluruh unduhan berkas fisik final dilakukan melalui *base URL tepercaya* yang dikonfigurasi secara statis pada environment aplikasi.
5. **Pemisahan Penyimpanan & Hash Immutability:** Berkas PDF awal dan final disimpan pada private storage. Berkas final dihitung hash SHA-256-nya dan tidak boleh diubah 1 byte pun setelah stempel QR dibubuhkan.

---

## 2. SPESIFIKASI ENDPOINT OUTBOUND MBKM -> INFOR-ARSIP

### 2.1. Endpoint Ingestion: Pendaftaran Surat Magang untuk Stempel QR
- **URL:** `{INFOR_ARSIP_BASE_URL}/api/v1/documents/issue`
- **Metode:** `POST`
- **Content-Type:** `multipart/form-data`
- **Headers Wajib:**
  ```http
  Authorization: Bearer <INFOR_ARSIP_API_KEY>
  Idempotency-Key: <uuid-v4-transaksi>
  Accept: application/json
  ```
- **Form Data Payload:**
  - `file` (Binary File PDF, Wajib): Berkas fisik PDF awal tanpa QR dan tanpa gambar tanda tangan visual.
  - `source_document_id` (String, Wajib): ID unik surat pada sistem MBKM (misal: `SURAT-MBKM-2026-0081`).
  - `approval_ref` (String, Wajib): Kode referensi persetujuan Kaprodi (misal: `APV-MBKM-2026-X8K1M9Q4`).
  - `preliminary_pdf_hash` (String, 64 kar, Wajib): Hash SHA-256 berkas PDF awal sebelum dikirim.
  - `document_number` (String, Wajib): Nomor surat resmi dinas.
  - `document_type` (String, Wajib): Bernilai tetap `surat_magang`.
  - `applicant_name` (String, Wajib): Nama lengkap mahasiswa pemohon.
  - `applicant_reference` (String, Opsional): NIM mahasiswa pemohon.
  - `approver_name` (String, Wajib): Nama lengkap dan gelar Kaprodi yang menyetujui.
  - `approver_title` (String, Wajib): Jabatan resmi Kaprodi (misal: `Ketua Program Studi Informatika`).
  - `organization` (String, Wajib): Nama institusi (`UIN Sultan Maulana Hasanuddin Banten`).
  - `department` (String, Wajib): Nama jurusan (`Program Studi Informatika`).
  - `approved_at` (String ISO-8601, Wajib): Waktu persetujuan resmi di MBKM.

- **Respon Sukses (202 Accepted):**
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

- **Respon Replay Sama (202 / 200 Idempotent):**
  Mengembalikan status pemrosesan yang sama tanpa membuat antrean ganda.

- **Respon Konflik (409 Conflict):**
  Dikembalikan jika `Idempotency-Key` sama namun fingerprint payload berbeda (indikasi manipulasi data / race condition).
  ```json
  {
    "status": "error",
    "code": "ERR_IDEMPOTENCY_CONFLICT",
    "message": "Idempotency-Key telah digunakan dengan payload yang berbeda."
  }
  ```

- **Respon Validasi Gagal (422 Unprocessable Entity):**
  Dikembalikan jika jenis dokumen bukan `surat_magang`, berkas bukan PDF valid, atau approval sudah pernah digunakan (*consumed*).

---

### 2.2. Endpoint Rekonsiliasi Status Transaksi
Digunakan oleh MBKM apabila terjadi timeout jaringan saat memanggil endpoint ingestion atau webhook belum diterima setelah batas waktu tertentu.

- **URL:** `{INFOR_ARSIP_BASE_URL}/api/v1/documents/by-idempotency/{key}/status`
- **Metode:** `GET`
- **Headers Wajib:**
  ```http
  Authorization: Bearer <INFOR_ARSIP_API_KEY>
  Accept: application/json
  ```
- **Respon Sukses Saat Dokumen Selesai Terbit (200 OK):**
  ```json
  {
    "status": "issued",
    "document_id": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d",
    "idempotency_key": "c9a646d3-9c61-4cc9-bc8c-8e434f8a9e22",
    "final_pdf_sha256": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
    "issued_at": "2026-11-23T10:51:15Z",
    "download_endpoint": "/api/v1/documents/9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d/download"
  }
  ```

- **Respon Saat Dokumen Masih Diproses (200 OK):**
  ```json
  {
    "status": "processing",
    "idempotency_key": "c9a646d3-9c61-4cc9-bc8c-8e434f8a9e22",
    "message": "Dokumen sedang dalam antrean pemrosesan stempel QR."
  }
  ```

- **Respon Saat Gagal Definitif (200 OK):**
  ```json
  {
    "status": "failed",
    "idempotency_key": "c9a646d3-9c61-4cc9-bc8c-8e434f8a9e22",
    "failure_code": "ERR_APPROVAL_VERIFICATION_FAILED",
    "failure_reason": "Backend MBKM menolak approval atau hash PDF awal tidak cocok."
  }
  ```

---

### 2.3. Endpoint Pengambilan PDF Final Privat
Digunakan oleh MBKM untuk mengunduh byte stream PDF fisik final bertanda QR resmi.

- **URL:** `{INFOR_ARSIP_BASE_URL}/api/v1/documents/{document_id}/download`
- **Metode:** `GET`
- **Headers Wajib:**
  ```http
  Authorization: Bearer <INFOR_ARSIP_API_KEY>
  Accept: application/pdf
  ```
- **Respon Sukses (200 OK):**
  - Content-Type: `application/pdf`
  - Content-Disposition: `attachment; filename="Surat_Magang_Resmi_{document_id}.pdf"`
  - Body: Raw Binary PDF Stream bertanda stempel QR resmi.
- **Respon Penolakan (403 Forbidden):**
  Dikembalikan jika ID dokumen bukan milik aplikasi yang sedang terautentikasi (Proteksi Anti-IDOR).
- **Respon Belum Siap (409 Conflict):**
  Dikembalikan jika dokumen masih berstatus `processing`.

---

## 3. SPESIFIKASI ENDPOINT INBOUND INFOR-ARSIP -> MBKM

### 3.1. Endpoint Verifikasi Approval Silang (Cross-Verification)
Dipanggil secara synchronous oleh Queue Worker Infor-Arsip sebelum memulai perenderan stempel QR.

- **URL:** `{MBKM_BASE_URL}/api/v1/infor-arsip/verify-approval`
- **Metode:** `POST`
- **Headers Wajib:**
  ```http
  Authorization: Bearer <MBKM_SERVICE_TOKEN>
  Content-Type: application/json
  Accept: application/json
  ```
- **Request Body Payload:**
  ```json
  {
    "approval_ref": "APV-MBKM-2026-X8K1M9Q4",
    "source_document_id": "SURAT-MBKM-2026-0081",
    "preliminary_pdf_hash": "a1b2c3d4e5f67890123456789abcdef0123456789abcdef0123456789abcdef0"
  }
  ```
- **Respon Sah dari MBKM (200 OK):**
  ```json
  {
    "status": "valid",
    "source_document_id": "SURAT-MBKM-2026-0081",
    "document_number": "B-102/Un.17/FST/IF/PP.00.9/11/2026",
    "prodi_nama": "Informatika",
    "kaprodi_nama": "Dr. Fulan, M.T.",
    "kaprodi_nip": "198001012005011001",
    "approved_at": "2026-11-23T10:45:00Z"
  }
  ```

---

### 3.2. Webhook Notifikasi Penerbitan Dokumen Resmi
Dipanggil oleh Infor-Arsip ke webhook listener MBKM setelah PDF final tersimpan aman di storage privat dan hash SHA-256 tercatat.

- **URL:** `{MBKM_BASE_URL}/api/v1/infor-arsip/webhook/document-published`
- **Metode:** `POST`
- **Headers Wajib:**
  ```http
  Content-Type: application/json
  X-Infor-Arsip-Signature: <hmac-sha256-signature>
  X-Infor-Arsip-Timestamp: <unix-timestamp>
  ```
- **Rumus Tanda Tangan HMAC:**
  `hash_hmac('sha256', $rawPayload, $sharedWebhookSecret)`
- **Request Body Payload (Ringan, Tanpa File PDF Besar):**
  ```json
  {
    "event_id": "evt-7f8e9d0a-1b2c-3d4e-5f6a-7b8c9d0e1f2a",
    "event_type": "document.published",
    "document_id": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d",
    "source_document_id": "SURAT-MBKM-2026-0081",
    "idempotency_key": "c9a646d3-9c61-4cc9-bc8c-8e434f8a9e22",
    "final_pdf_sha256": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
    "issued_at": "2026-11-23T10:51:15Z"
  }
  ```
- **Respon yang Diharapkan dari MBKM (200 OK):**
  MBKM wajib merespons 200 OK setelah menjadwalkan/mengunduh berkas fisik PDF final via endpoint unduhan privat.

---

### 3.3. Webhook Notifikasi Kegagalan Penerbitan Definitif
Dipanggil jika permohonan penerbitan gagal secara definitif (misalnya PDF awal korup atau approval ditolak backend).

- **URL:** `{MBKM_BASE_URL}/api/v1/infor-arsip/webhook/document-failed`
- **Metode:** `POST`
- **Request Body Payload:**
  ```json
  {
    "event_id": "evt-failed-1a2b3c4d",
    "event_type": "document.failed",
    "source_document_id": "SURAT-MBKM-2026-0081",
    "idempotency_key": "c9a646d3-9c61-4cc9-bc8c-8e434f8a9e22",
    "failure_code": "ERR_PDF_LAYOUT_INCOMPATIBLE",
    "message": "Dimensi halaman PDF tidak cocok dengan area stempel QR.",
    "failed_at": "2026-11-23T10:51:15Z"
  }
  ```

---

## 4. ENDPOINT VERIFIKASI PUBLIK (QR CODE SCAN)

- **URL:** `{INFOR_ARSIP_BASE_URL}/v/{token}`
- **Metode:** `GET`
- **Akses:** Publik (Bebas login, tanpa otentikasi)
- **Karakteristik Keamanan:**
  - `token`: String acak 256-bit (URL-safe base64 / hex).
  - Database mencari berdasarkan `sha256(token)`.
  - Header respon: `Cache-Control: no-store`, `Referrer-Policy: no-referrer`.
  - **TIDAK MELAYANI UNDUHAN BERKAS PDF**.
- **Data Publik yang Ditampilkan:**
  1. Status Validasi: `Dokumen Terdaftar dan Berlaku` / `Dokumen Telah Dicabut`.
  2. Judul: `Validasi Dokumen`.
  3. Nomor Surat Resmi Dinas.
  4. Jenis Surat: `Surat Magang`.
  5. Nama Pemohon: Nama Mahasiswa.
  6. Pejabat Pengesah: Nama & Gelar Kaprodi.
  7. Jabatan: Ketua Program Studi Informatika.
  8. Lembaga: UIN Sultan Maulana Hasanuddin Banten.
  9. Tanggal Persetujuan: Tanggal resmi tanpa jam (misal: `23 November 2026`).
