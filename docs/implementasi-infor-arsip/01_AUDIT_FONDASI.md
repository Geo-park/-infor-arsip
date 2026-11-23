# LAPORAN AUDIT FONDASI & KESIAPAN SISTEM INFOR-ARSIP
## Audit Awal Lingkungan, Arsitektur, dan Kepatuhan Interoperabilitas (Versi 1.0)

**Proyek:** Infor-Arsip — Sistem Pengarsipan & Verifikasi Dokumen Magang  
**Institusi:** Program Studi Informatika, UIN Sultan Maulana Hasanuddin Banten  
**Tanggal Audit:** 23 November 2026  
**Auditor:** Lead System Architect, Security Engineer, & Integration Engineer  
**Dokumen Acuan:**  
1. `PONDASI_PENGEMBANGAN_INFOR_ARSIP.md` (Versi 1.0, 23 November 2026)  
2. `pondasi_integrasi.md` (Versi 1.0, 22 November 2026)  
3. `mbkm_fakultas/docs/audit-integrasi-tahap-2/06_LAPORAN_KESELURUHAN_PONDASI_INTEGRASI.md`

---

## 1. PENDAHULUAN & RUANG LINGKUP AUDIT

Audit Fondasi ini dilakukan sebagai tahapan paling awal (**Fase 0 — Persiapan Aman**) sebelum konstruksi kode aplikasi Infor-Arsip dimulai. Tujuan audit adalah memetakan kondisi awal repositori, mengevaluasi kesiapan lingkungan eksekusi lokal (PHP, Composer, database PostgreSQL), memastikan kepatuhan mutlak terhadap batasan ruang lingkup MVP, serta menyelaraskan kontrak integrasi dengan sistem mitra MBKM Fakultas.

### Ruang Lingkup MVP yang Ditegakkan:
1. **Satu Jenis Dokumen Eksklusif:** Sistem hanya melayani dan mengarsipkan **Surat Magang**. Seluruh modul pengajuan jenis surat lain (SK, seminar, surat rekomendasi, katalog jenis surat dinamis) **dikeluarkan sepenuhnya** dari ruang lingkup MVP.
2. **Satu Akun Admin Operasional:** Infor-Arsip hanya memiliki 1 akun internal administrator untuk pemantauan arsip, rotasi kredensial aplikasi terintegrasi, dan pencabutan surat (*revocation*). Tidak dibangun sistem multi-role, Superadmin, operator, atau akun mahasiswa.
3. **Pemisahan Basis Data Otonom:** Infor-Arsip berjalan di atas PostgreSQL mandiri. Sistem MBKM berjalan di atas MySQL. **Dilarang keras melakukan query lintas-database (*cross-database query*)** maupun replikasi langsung antartabel.
4. **Validasi Persetujuan Dua Arah:** Infor-Arsip tidak menggantikan persetujuan Kaprodi. Infor-Arsip wajib memvalidasi keabsahan persetujuan Kaprodi ke backend MBKM sebelum mencetak QR dan menerbitkan dokumen.

---

## 2. AUDIT KONDISI EKSISTING REPOSITORI & LINGKUNGAN KERJA

### 2.1. Status Repositori Lokal
- **Path Direktori:** `c:\Users\subag\Documents\mbkm\infor-arsip`
- **Kondisi Awal:** Direktori belum memiliki source code aplikasi Laravel (belum ada `composer.json`, `app/`, `config/`, atau `artisan`).
- **File Acuan Tersedia:** Terdapat file master arsitektur `PONDASI_PENGEMBANGAN_INFOR_ARSIP.md` (270 baris) yang menjadi acuan tunggal yang sah.
- **Status Git:** Telah diinisialisasi repositori Git lokal (`git init`). Branch default: `master`. Belum ada commit sebelumnya.

### 2.2. Audit Tooling & Runtime Environment
Berdasarkan pemeriksaan langsung pada CLI mesin pengembangan:

| Komponen Tooling | Versi Terdeteksi | Status Kesiapan | Catatan Evaluasi Teknis |
|---|---|---|---|
| **PHP Runtime** | PHP 8.5.6 (cli) NTS MSVC 2022 x64 | **READY** | Memenuhi spesifikasi modern Laravel 11/12. OPcache aktif. |
| **Dependency Manager** | Composer 2.9.5 | **READY** | Siap untuk inisialisasi package Laravel dan dependensi terkait. |
| **PostgreSQL Client / Service** | `psql` CLI tidak berada di system PATH | **ACTION REQUIRED** | PostgreSQL service perlu dikonfigurasi pada environment lokal / driver `pdo_pgsql` perlu diverifikasi pada PHP runtime untuk Fase 1. |
| **Git Version Control** | Git terpasang | **READY** | Repositori terinisialisasi bersih tanpa file sampah atau kredensial bocor. |

### 2.3. Ekstensi PHP yang Diwajibkan untuk Infor-Arsip
Untuk menjalankan seluruh fungsi Infor-Arsip sesuai `PONDASI`, ekstensi PHP berikut wajib dipastikan aktif:
- `pdo_pgsql` & `pgsql`: Driver utama koneksi basis data PostgreSQL.
- `openssl`: Pembuatan token acak 256-bit berstandar kriptografi (`random_bytes`) dan verifikasi tanda tangan HMAC-SHA256.
- `fileinfo`: Validasi MIME type dan struktur berkas PDF awal secara independen dari ekstensi file.
- `gd` atau `imagick`: Diperlukan oleh generator QR code (misalnya `simplesoftwareio/simple-qrcode` atau `bacon/bacon-qr-code`).
- `bcmath` / `ctype` / `mbstring` / `xml`: Persyaratan standar Laravel dan library manipulasi PDF (FPDI / TCPDF).

---

## 3. AUDIT KESELARASAN INTEROPERABILITAS MBKM – INFOR-ARSIP

Berdasarkan laporan keselarasan `06_LAPORAN_KESELURUHAN_PONDASI_INTEGRASI.md` pada sistem MBKM, dilakukan pemetaan kepatuhan timbal balik pada Infor-Arsip:

```mermaid
flowchart TD
    subgraph MBKM["Sistem MBKM (MySQL)"]
        M1[Pengajuan Mahasiswa] --> M2[Persetujuan Kaprodi]
        M2 --> M3[Render PDF Awal & Hitung SHA256]
        M3 --> M4[POST /api/v1/documents/issue]
        M7[Simpan Final Privat & Status Terbit] <-- Unduh PDF & Verifikasi SHA256 -- M6[GET /documents/{id}/download]
        M5[Webhook Listener] <-- Notifikasi Terbit -- M5A[Webhook HMAC]
    end

    subgraph INFOR_ARSIP["Sistem Infor-Arsip (PostgreSQL)"]
        I1[Endpoint Ingestion 202 Accepted] --> I2[Antrean Job Penerbitan]
        I2 --> I3[Verifikasi Approval ke MBKM via Bearer]
        I3 --> I4[Generate QR Token 256-bit]
        I4 --> I5[Stempel QR di Koordinat Tetap 30x30 mm]
        I5 --> I6[Hitung SHA256 Final & Simpan Privat]
        I6 --> I7[Kirim Webhook Published ke MBKM]
        I6 --> I8[Endpoint Unduh Privat MBKM]
        I6 --> I9[Halaman Validasi Publik /v/token]
    end

    M4 --> I1
    I3 -.-> M2
    I7 --> M5
    M6 --> I8
```

### Matriks Kepatuhan Lintas Sistem:

| Parameter Integrasi | Ketetapan MBKM (Hasil Audit Tahap 2) | Ketetapan Infor-Arsip (PONDASI v1.0) | Status Keselarasan |
|---|---|---|---|
| **Jenis Dokumen** | `surat_pengantar` / `surat_keterangan` (internal MBKM) dipetakan ke `surat_magang` | `document_type = 'surat_magang'` (eksklusif) | **ALIGNED** (Wajib normalisasi payload pada controller) |
| **Idempotency Key** | UUIDv4 via header `Idempotency-Key` / `X-Idempotency-Key` | Wajib UUIDv4 via header `Idempotency-Key` | **ALIGNED** |
| **Deduplikasi Transaksi** | MBKM mencatat `sync_status = 'processing'` | Infor-Arsip mencatat `issuance_attempts` dengan unique constraint `(application_id, idempotency_key)` | **ALIGNED** |
| **Pencegahan Phantom Issuance** | MBKM menolak status `terbit` jika berkas PDF fisik final belum diunduh dan diverifikasi SHA-256 | Infor-Arsip mewajibkan commit berkas final ke storage privat dan pencatatan SHA-256 sebelum mengirim webhook | **ALIGNED** |
| **Pencegahan Replay Webhook** | Toleransi timestamp 300 detik (`X-Infor-Arsip-Timestamp`) + signature cache lock 10 menit | Infor-Arsip wajib menyertakan signature HMAC-SHA256 atas raw body + header timestamp saat menembak webhook MBKM | **ALIGNED** |
| **Verifikasi Approval Silang** | MBKM menyediakan `POST /api/v1/infor-arsip/verify-approval` dengan parameter `approval_ref`, `source_document_id`, `preliminary_pdf_hash` | Queue worker Infor-Arsip wajib memanggil endpoint ini sebelum merender QR | **ALIGNED** |
| **Pencabutan Kredensial** | Mendukung array `revoked_tokens` untuk isolasi kunci yang terpapar | Infor-Arsip mendukung rotasi dan status `is_active = false` / `revoked_at` pada tabel `integrated_applications` | **ALIGNED** |

---

## 4. TEMUAN AUDIT KEAMANAN & MANAJEMEN RISIKO

### 4.1. [RISK-01] Penentuan Koordinat Tetap Stempel QR (Posisi X, Y)
- **Tingkat Risiko:** **MEDIUM**
- **Temuan:** Bagian 5 dan Bagian 14 `PONDASI` menetapkan bahwa koordinat X/Y penempatan QR code berukuran 30×30 mm di atas blok tanda tangan Kaprodi harus bernilai tetap dan dikonfigurasikan di file konfigurasi (`config/infor_arsip.php`). Namun, angka koordinat absolut X dan Y saat ini **belum diputuskan** karena menunggu contoh fisik PDF surat magang resmi dari MBKM/Prodi.
- **Mitigasi:**
  1. Parameter koordinat X, Y, halaman sasaran, dan toleransi bounding box didefinisikan secara modular melalui konfigurasi Laravel (`config/infor_arsip.php` dan environment variable).
  2. Disediakan mekanisme validasi parser: jika dimensi halaman tidak sesuai standar A4 atau area stempel QR berpotensi menimpa teks nama/jabatan Kaprodi, proses penerbitan wajib digagalkan secara definitif dengan kode kesalahan `ERR_PDF_LAYOUT_INCOMPATIBLE`.

### 4.2. [RISK-02] Kerentanan SSRF pada Alur Unduhan PDF Final
- **Tingkat Risiko:** **HIGH**
- **Temuan:** Sistem MBKM membutuhkan endpoint untuk mengunduh berkas fisik PDF final setelah menerima webhook. Jika Infor-Arsip mengirimkan URL absolut arbitrer pada webhook, atau jika MBKM menerima URL yang tidak terverifikasi, terdapat potensi eksploitasi Server-Side Request Forgery (SSRF) atau pengalihan ke jaringan privat internal.
- **Mitigasi:**
  1. Webhook Infor-Arsip **hanya mengirimkan metadata**: `event_id`, `document_id`, `status: 'issued'`, `final_pdf_sha256`, dan `issued_at`.
  2. MBKM mengunduh dokumen secara privat ke Infor-Arsip menggunakan **Base URL tepercaya yang dikonfigurasi secara statis** ditambah ID dokumen: `GET {INFOR_ARSIP_BASE_URL}/documents/{document_id}/download`.
  3. Endpoint download Infor-Arsip memvalidasi kepemilikan dokumen berdasarkan Bearer token aplikasi yang sah (tidak melayani unduhan untuk ID dokumen milik aplikasi lain / Anti-IDOR).

### 4.3. [RISK-03] Kebocoran Data Pribadi pada Halaman Verifikasi Publik
- **Tingkat Risiko:** **HIGH**
- **Temuan:** Pemindaian QR code akan mengarahkan pengguna umum ke URL publik `https://<domain-resmi>/v/<token-acak>`. Apabila endpoint ini mengembalikan data identitas mahasiswa secara berlebihan atau mengekspos tautan unduh berkas PDF, akan terjadi pelanggaran privasi data akademik.
- **Mitigasi:**
  1. **Strict Whitelist Payload Publik:** Hanya menampilkan Nama Mahasiswa, Nomor Surat Resmi, Jenis Dokumen (`Surat Magang`), Nama Kaprodi, Jabatan Kaprodi, Nama Program Studi/Fakultas, dan Tanggal Persetujuan (tanpa jam).
  2. **Data yang Dilarang Keras Tampil:** NIM mahasiswa, NIP dosen, alamat/nama instansi tempat magang, semester/periode akademik, berkas PDF mentah, tautan unduh, hash kriptografis lengkap, dan log approval internal.
  3. **Penyimpanan Hash-Only:** Database hanya menyimpan `sha256(token)`. Token mentah 256-bit tidak pernah dipersist di basis data maupun log aplikasi.

---

## 5. KESIMPULAN & REKOMENDASI TAHAP SELANJUTNYA

### Kesimpulan Audit:
Pondasi arsitektur Infor-Arsip v1.0 berada dalam kondisi **SEHAT, KONSISTEN, DAN SIAP DIIMPLEMENTASIKAN**. Tidak ditemukan kontradiksi antara spesifikasi Infor-Arsip dengan implementasi aktual pada sistem MBKM Fakultas.

### Rekomendasi Langkah Kerja (Fase 0 & Fase 1):
1. Dokumentasikan seluruh catatan perubahan dan perencanaan struktur pada `02_CHANGELOG.md`.
2. Formulasikan matriks pengujian dan kriteria penerimaan pada `03_HASIL_TESTING.md`.
3. Standarisasikan spesifikasi endpoint dan skema payload pada `04_KONTRAK_API.md`.
4. Rangkum kesiapan implementasi, daftar pending, dan rencana mitigasi pada `05_STATUS_IMPLEMENTASI.md`.
5. Siapkan inisialisasi framework Laravel dan skema migrasi database PostgreSQL (Fase 1).
