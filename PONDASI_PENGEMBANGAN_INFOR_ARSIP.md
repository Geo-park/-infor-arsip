# PONDASI PENGEMBANGAN INFOR-ARSIP

**Versi:** 1.0 — 23 November 2026  
**Sistem:** Infor-Arsip, Program Studi Informatika, UIN Sultan Maulana Hasanuddin Banten  
**Status:** Dokumen acuan pengembangan aplikasi **Infor-Arsip**, bukan dokumen implementasi MBKM dan bukan klaim bahwa API sudah tersedia.  
**Referensi interoperabilitas:** `pondasi_integrasi.md` dan laporan penyelarasan MBKM (`06_LAPORAN_KESELURUHAN_PONDASI_INTEGRASI.md`). Bila ada perbedaan scope, keputusan MVP terbaru di dokumen ini berlaku untuk Infor-Arsip, dan perubahan kontrak antarsistem wajib diselaraskan dua pihak.

## 1. Ringkasan proyek dan tujuan

Infor-Arsip adalah aplikasi Laravel + PostgreSQL yang menerima **surat magang** yang telah disetujui Kaprodi di MBKM, memeriksa keabsahan approval beserta hash PDF awal ke backend MBKM, menambahkan QR verifikasi pada **posisi tetap** di blok tanda tangan Kaprodi, menyimpan dokumen final privat secara permanen, dan mengabarkan hasil penerbitan ke MBKM. MBKM mengambil PDF final dari endpoint privat, memeriksa hash, lalu menampilkan unduhan kepada mahasiswa. Infor-Arsip juga menyediakan halaman **verifikasi publik** dan panel **satu akun Admin** untuk mengawasi arsip, integrasi, insiden, serta pencabutan surat.

**Batas utama:** QR menautkan ke registrasi dan persetujuan administratif, **bukan tanda tangan elektronik tersertifikasi**. Hash SHA-256 menguji integritas byte PDF, bukan membuktikan identitas penandatangan secara kriptografis. Verifikasi scan QR tidak otomatis membuktikan file yang sedang dipegang identik dengan PDF resmi; pembuktian identitas file memerlukan perbandingan hash berkas terhadap arsip final.

## 2. Scope MVP yang sudah diputuskan

| Bidang | Ketetapan wajib |
|---|---|
| Jenis dokumen | **Hanya 1 jenis: surat magang**. Jangan bangun modul penerbitan SK, seminar, surat lain, atau katalog jenis surat di MVP. |
| Sumber dokumen | MBKM melalui API service-to-service. Infor-Arsip tidak menyediakan formulir pengajuan mahasiswa. |
| Persetujuan | Kaprodi melalui backend MBKM; Admin Infor-Arsip **tidak menggantikan** persetujuan Kaprodi. |
| QR | Diterbitkan oleh Infor-Arsip; **koordinat tetap** pada area tanda tangan Kaprodi. QR menggantikan gambar tanda tangan visual, tetapi nama/jabatan Kaprodi tetap tercetak. Tidak ada deteksi OCR posisi tanda tangan. |
| Akun internal | **Satu akun Admin Infor-Arsip**, melihat semua arsip dan melakukan fungsi operasional yang diizinkan. Tidak perlu role Superadmin, operator, Kaprodi, atau mahasiswa di aplikasi Infor-Arsip. |
| Pencabutan | **Hanya Admin Infor-Arsip** melalui tindakan autentikasi, alasan wajib, dan audit permanen. Dokumen final tetap diarsipkan. |
| Mekanisme penerbitan | **Asynchronous**: antrian/job, webhook hasil, dan endpoint pengambilan PDF final secara privat untuk MBKM. |
| Basis data | PostgreSQL independen dari MySQL MBKM; **tidak** melakukan query silang DB. |
| Status publik | Terdaftar dan berlaku / dicabut / tidak ditemukan (pesan tidak mengungkap data yang tak perlu). |
| Penyimpanan PDF | Private storage; tidak melalui symlink publik. |

### Di luar scope MVP

Multi-admin, hierarki role, penerbitan manual oleh admin, template/jenis surat lain, pengesahan digital tersertifikasi, OCR penempatan QR, tanda tangan gambar, unduh PDF lewat halaman QR publik, dashboard mahasiswa di Infor-Arsip, dan sinkronisasi langsung database MBKM.

## 3. Batas kewenangan kedua aplikasi

| Kegiatan | MBKM | Infor-Arsip |
|---|---|---|
| Menerima pengajuan mahasiswa | Pemilik | Tidak |
| Memeriksa kelayakan/prodi | Pemilik | Tidak |
| Mengeluarkan persetujuan Kaprodi | Pemilik | **Memvalidasi** via API internal MBKM |
| Menetapkan nomor surat | Mengikuti otoritas penomoran MBKM/Prodi yang sah | Menyimpan nomor, **tidak menerbitkan nomor baru** dalam MVP |
| Merender PDF awal tanpa QR | Ya | Menerima, memeriksa |
| Membuat URL dan QR | Tidak | Ya |
| Menempatkan QR ke PDF & hitung hash final | Tidak | Ya |
| Menyimpan arsip resmi final | Boleh menyimpan salinan hasil unduh | **Pemilik arsip final otoritatif** |
| Mengunduh ke mahasiswa | Ya, hanya surat miliknya setelah file sah | Tidak menyediakan unduh publik |
| Mengelola pencabutan arsip | Menerima informasi status pencabutan | **Admin Infor-Arsip saja** |

## 4. Alur penerbitan asinkron

```mermaid
sequenceDiagram
    autonumber
    participant M as MBKM
    participant I as Infor-Arsip API
    participant V as API Approval MBKM
    participant Q as Queue Worker
    participant S as Private Storage/PG
    M->>I: POST /api/v1/documents/issue (PDF tanpa QR, metadata, Idempotency-Key)
    I->>I: Autentikasi, validasi payload, deduplikasi transaksi
    I-->>M: 202 processing + document_id
    I->>Q: Job penerbitan
    Q->>V: Verifikasi approval + source_document_id + SHA256 awal
    V-->>Q: Valid hanya jika approval Kaprodi sesuai
    Q->>Q: Buat token QR, tempel koordinat tetap, render PDF final
    Q->>S: Simpan final privat, hash SHA256, commit issued
    Q-->>M: Webhook document-published (metadata, ID, hash)
    M->>I: GET /api/v1/documents/{document_id}/download (Bearer)
    I-->>M: Byte PDF final privat
    M->>M: Verifikasi SHA256, simpan privat, baru status terbit
```

**Urutan wajib:** Infor-Arsip baru boleh menganggap `issued` setelah PDF final berhasil dibuat, disimpan dan hash final terekam secara konsisten. Webhook hanya memberi tahu; MBKM tidak boleh menganggap surat dapat diunduh mahasiswa sebelum file final diterima, hash diverifikasi, dan tersimpan di sisi MBKM.

**Pengiriman webhook:** gunakan job terpisah dengan retry terbatas dan backoff; kegagalan webhook **bukan** kegagalan penerbitan resmi yang sudah berhasil. MBKM dapat melakukan rekonsiliasi/polling menggunakan idempotency key. Untuk MVP, satu permintaan surat dapat memiliki banyak delivery attempt webhook tetapi **hanya satu** penerbitan dokumen resmi.

## 5. Aturan PDF dan koordinat QR

1. Terima hanya PDF surat magang dengan layout/tata letak yang disepakati. Validasi jenis berkas melalui MIME, magic bytes/struktur PDF, ukuran, jumlah halaman, dan keamanan parser; jangan hanya percaya ekstensi.
2. **Koordinat QR tetap dan dikonfigurasi**, bukan dicari otomatis. Tentukan halaman sasaran, koordinat X/Y, ukuran 30×30 mm dan sistem satuan/asal koordinat dalam `config/`, diverifikasi dengan contoh PDF resmi. Angka X/Y produksi **belum diputuskan**; jangan mengarang posisi tepat dari margin tanpa mengukur contoh.
3. Jika template/ukuran halaman tidak cocok atau QR berpotensi menimpa teks, **gagalkan penerbitan secara definitif**; jangan meletakkan QR sembarangan.
4. PDF awal **tidak** boleh mengandung tanda tangan gambar maupun QR. QR menggantikan tanda tangan visual dalam area yang disiapkan, tidak menutup nama dan jabatan Kaprodi.
5. QR berisi URL publik `https://<domain-resmi>/v/<token-acak>`. Token minimum 128 bit, direkomendasikan 256 bit menggunakan generator kriptografi, tidak boleh nomor surat/NIM/ID berurutan. Simpan `sha256(token)` untuk pencarian, bukan token mentah di database/log. URL token dimasukkan ke PDF saat render final; tidak perlu menyimpan token mentah sesudahnya.
6. Hitung SHA-256 **setelah QR tertempel**; PDF final bersifat immutable. Jangan memodifikasi PDF setelah hash dihitung.
7. Penyimpanan final dipisahkan dari staging, dapat diakses hanya lewat controller internal berotorisasi; jangan expose `storage:link` untuk dokumen final.

## 6. Modul aplikasi Infor-Arsip

| Modul | Fungsi MVP |
|---|---|
| Login Admin | Satu akun internal; password hash aman, session hardening, login throttling, logout, CSRF, MFA bila memungkinkan. Tidak ada registrasi publik. |
| Dashboard Admin | Total arsip, berlaku, dicabut, penerbitan proses/gagal, antrean integrasi dan insiden; tidak memerlukan sistem role kompleks. |
| Arsip Surat Magang | Cari, filter, lihat metadata privat, pratinjau/unduh PDF final oleh Admin, lihat rincian approval, hash, dan asal MBKM. |
| Pencabutan Surat | Admin melakukan aksi revoke dengan alasan wajib, konfirmasi, audit log, tanpa menghapus PDF final; mencegah pencabutan berulang tanpa tujuan. |
| Integrasi Aplikasi | Kredensial MBKM, scope API, status credential, rotasi/revokasi, batas request, idempotency; jangan tampilkan secret setelah penerbitan. |
| Job & Riwayat Integrasi | Lihat status job, kegagalan definitif, unknown/rekonsiliasi, delivery webhook dan kegagalan pengiriman. |
| Audit & Security Events | Jejak tidak mudah dimodifikasi untuk issuance, revoke, login admin, key rotation, error dan ancaman. |
| Verifikasi Publik | Halaman bebas login saat scan QR, hanya metadata publik yang disetujui. |

## 7. Model data PostgreSQL (rancangan implementasi)

### Entitas inti

1. `users` — tepat satu akun **Admin** operasional dalam deployment MVP. Kolom `id`, `name`, `email`, `password`, `is_active`, `last_login_at`, timestamps. Tidak perlu fitur CRUD banyak user atau role switching; pembatasan satu akun ditegakkan pada provisioning dan kebijakan aplikasi.
2. `integrated_applications` — `id UUID`, `code` unik (`mbkm`), `name`, `credential_hash`/identitas key, `is_active`, `revoked_at`, `last_used_at`, timestamps. Kredensial disimpan di secret manager/environment atau dalam bentuk hash yang dapat dibandingkan aman; tidak simpan key mentah.
3. `documents` — `id UUID`, `application_id FK`, `source_document_id`, `approval_ref`, `idempotency_key`, `document_number`, `document_type` (nilai tetap `surat_magang`), `applicant_name` (private), `applicant_reference` (private), `verification_token_hash UNIQUE`, `final_pdf_path`, `final_pdf_sha256 CHAR(64)`, `status` (`issued`/`revoked`), `issued_at`, `revoked_at`, `revoked_by_user_id`, `revocation_reason`, timestamps. **Hanya dokumen yang issued menjadi dokumen resmi.**
4. `document_approvals` — `id UUID`, `document_id UNIQUE FK`, `source_approval_id`, `approver_name`, `approver_title`, `organization`, `department`, `approved_at`, `preliminary_pdf_sha256`, `source_document_id`. Simpan metadata privat yang diperlukan; subset publik dihasilkan eksplisit.
5. `issuance_attempts` — `id UUID`, `application_id FK`, `source_document_id`, `approval_ref`, `idempotency_key`, `request_fingerprint`, `document_id NULLABLE FK`, `state` (`received`, `processing`, `issued`, `failed`, `unknown`), `failure_code`, `failed_at`, timestamps. Unique `(application_id, idempotency_key)` dan perikatan approval/source document yang tepat.
6. `webhook_deliveries` — `id UUID`, `issuance_attempt_id FK`, `event_id`, `event_type`, `state` (`pending`, `delivered`, `retrying`, `failed`), `attempt_count`, `last_error_code`, `next_attempt_at`, timestamps. Jangan menyimpan payload berisi secret atau token mentah.
7. `audit_logs` — `id UUID`, `actor_type` (`admin`, `application`, `system`), `actor_id nullable`, `document_id nullable`, `issuance_attempt_id nullable`, `event_type`, `context_sanitized JSONB`, `created_at`; akses terbatas, retensi dan proteksi perubahan.
8. `security_events` — `id UUID`, `application_id nullable`, `category`, `severity`, `source_fingerprint`, `action_taken`, `resolved_at`, `created_at`; jangan simpan API key mentah.

### Relasi ERD

```mermaid
erDiagram
    USERS ||--o{ DOCUMENTS : revokes
    INTEGRATED_APPLICATIONS ||--o{ DOCUMENTS : issues_for
    INTEGRATED_APPLICATIONS ||--o{ ISSUANCE_ATTEMPTS : requests
    DOCUMENTS ||--|| DOCUMENT_APPROVALS : backed_by
    DOCUMENTS o|--o{ ISSUANCE_ATTEMPTS : realized_by
    ISSUANCE_ATTEMPTS ||--o{ WEBHOOK_DELIVERIES : notifies
    DOCUMENTS o|--o{ AUDIT_LOGS : audited
    ISSUANCE_ATTEMPTS o|--o{ AUDIT_LOGS : audited
    INTEGRATED_APPLICATIONS o|--o{ SECURITY_EVENTS : monitored
```

**Constraint wajib:** idempotency key unik per aplikasi, unique token hash, konsistensi status, satu QR per dokumen final, dan pencegahan approval dipakai untuk dua penerbitan berbeda. Pastikan concurrent requests ditangani dengan DB unique constraint + row lock/atomic transition, bukan hanya `firstOrCreate` tanpa mitigasi race. DB transaction **tidak atomik** dengan file storage: staging + write/rename aman, rollback/cleanup, dan reconciliation orphan wajib dirancang.

**Catatan scope:** jangan simpan `documents` dengan status `pending` sebagai registrasi resmi; proses yang belum issued dicatat pada `issuance_attempts`. Pada kegagalan definitif hapus file staging dan QR sementara (yang belum tercetak/terbit); pertahankan minimal audit kegagalan. Arsip `issued` yang sudah tercatat tidak otomatis dibatalkan karena webhook gagal atau timeout.

## 8. Kontrak REST API Infor-Arsip (target MVP, belum endpoint nyata)

Seluruh path merupakan **kontrak yang akan diimplementasikan**, bukan bukti aplikasi sudah menyediakan API. Jalur `/api/v1` dan format `Idempotency-Key` diselaraskan dengan `pondasi_integrasi.md` dan laporan MBKM terbaru. **Jangan mengaktifkan fallback ke API legacy** tanpa keputusan bersama dan pengujian kontrak.

| Metode | Endpoint | Pemanggil | Kegunaan |
|---|---|---|---|
| `POST` | `/api/v1/documents/issue` | MBKM (Bearer) | Upload multipart PDF awal dan metadata, respons `202 processing` + `document_id`/request ID |
| `GET` | `/api/v1/documents/by-idempotency/{key}/status` | MBKM (Bearer) | Rekonsiliasi `processing`/`issued`/`failed`/`unknown`, hash final jika issued |
| `GET` | `/api/v1/documents/{document_id}/download` | MBKM (Bearer) | Stream PDF final privat setelah issued, `application/pdf` + checksum tepercaya |
| `POST` | Endpoint MBKM `/api/v1/infor-arsip/verify-approval` | Infor-Arsip (Bearer internal) | Verifikasi approval Kaprodi, `source_document_id`, dan SHA-256 PDF awal |
| `POST` | Endpoint MBKM `/api/v1/infor-arsip/webhook/document-published` | Infor-Arsip (HMAC) | Notifikasi penerbitan resmi; cukup ID, hash final, status, event ID (tanpa PDF besar) |
| `POST` | Endpoint MBKM `/api/v1/infor-arsip/webhook/document-failed` | Infor-Arsip (HMAC) | Notifikasi kegagalan definitif dengan kode aman |
| `GET` | `/v/{token}` | Publik | Verifikasi status registry; **tidak** melayani PDF |

### Request minimal `POST /documents/issue`

- Header: `Authorization: Bearer <key>`, `Idempotency-Key: <uuid>`, `Accept: application/json`.
- Multipart: `file` (binary PDF), `source_document_id`, `approval_ref`, `preliminary_pdf_hash`, `document_number`, `document_type=surat_magang`, `applicant_name`, serta metadata Kaprodi minimum yang cocok dengan kontrak MBKM.
- Di sisi Infor-Arsip, **jangan percaya flag `approved=true` dari payload**; wajib panggil API verifikasi ke MBKM dan cocokan nomor surat, source document, approval, dan hash awal.
- Bila dokumen MBKM saat ini memakai nomenklatur `surat_pengantar`, lakukan pemetaan **eksplisit** ke satu jenis `surat_magang` pada kontrak resmi; jangan diam-diam menganggap `surat_keterangan` dan `surat_pengantar` keduanya otomatis masuk scope. Keputusan satu jenis surat adalah yang terbaru.

### Respons

- `202 Accepted` + `processing` bila request valid dan job sudah direkam/diantrikan.
- Replay key sama + fingerprint sama: kembalikan status penerbitan yang sama tanpa membuat dokumen baru.
- Replay key sama + fingerprint berbeda: `409 Conflict`.
- `400/422`: payload tidak valid; `401`: kredensial tidak sah; `403`: credential tidak punya scope; `413`: PDF melebihi batas; `429`: throttled; `503`: dependency belum siap. Jangan kebocorkan stack trace.
- `issued`: berikan `document_id`, SHA-256 PDF final dan endpoint download privat; jangan berikan PDF lewat endpoint publik.

### Pengamanan download dan webhook

- Hanya ID dokumen yang berasal dari aplikasi pemanggil yang diizinkan untuk diunduh. Batasi resource access bukan hanya sekadar Bearer token valid.
- Gunakan download endpoint yang dibangun dari **base URL tepercaya** + document ID tervalidasi. Jangan menerima `download_url` arbitrer dari payload webhook: cegah SSRF, redirect ke host lain, IP loopback/private tidak diizinkan, dan pencurian Authorization header.
- Webhook memakai HMAC-SHA256 atas raw body **dan timestamp dalam signature**, batas skew ±300 detik, event ID unik, penyimpanan deduplikasi atomik, dan signature comparison constant time. Retry event sama harus dijawab secara idempoten (2xx ketika efeknya sudah diterapkan), bukan memicu transisi ulang.
- Kegagalan delivery webhook bukan izin menerbitkan ulang dokumen.

## 9. State machine, failure & revoke

```text
issuance_attempt: received -> processing -> issued
                              |          |
                              |          +-> webhook pending/retry/delivered
                              +-> failed (definitif; cleanup staging; approval lama consumed)
                              +-> unknown (timeout/hasil ambigu -> reconcile, BUKAN failed)

document: issued -> revoked (khusus Admin + alasan + audit)
```

- **Gagal definitif**: hapus PDF sementara, token QR pending, dan registrasi belum issued; simpan audit minimum; MBKM harus meminta approval Kaprodi baru. Jangan pernah recycle approval lama.
- **Timeout/unknown**: periksa status transaksi di MBKM/Infor-Arsip dahulu; jangan hapus arsip resmi atau memaksa persetujuan ulang sebelum keadaan diketahui.
- **Issued dan MBKM gagal mengambil PDF**: arsip Infor-Arsip tetap issued; MBKM mengulang pengambilan memakai identitas dokumen sama, tanpa menerbitkan ulang.
- **Revoke**: hanya akun Admin Infor-Arsip. Rekam `revoked_at`, `revoked_by_user_id`, `revocation_reason`, event audit; halaman QR menampilkan **Dokumen Dicabut**, dengan informasi publik terbatas. PDF dan hash asli tetap tersimpan immutable. Jika diperlukan MBKM menerima event perubahan status, kontraknya perlu ditambahkan bersama kedua tim (belum ada di MVP integration contract).
- Jangan mengklaim QR menghapus surat yang dicabut secara fisik: status terbit/revoked adalah status registrasi yang dilihat lewat verifikasi.

## 10. Keamanan (Security Policy v1.0)

- **Admin**: satu akun saja, password Argon2id/bcrypt, login throttle dan MFA bila dapat disediakan, session secure/httpOnly/SameSite, CSRF, logout, tanpa registrasi terbuka; backup/recovery admin diproteksi secara operasional.
- **Service API**: HTTPS production, credential per aplikasi, scope minimum, hash/secret manager, rotasi dan revoke token, limit ukuran/kecepatan, signed webhook, otorisasi per objek, request fingerprint dan idempotency.
- **URL QR publik**: token 256-bit, hash-only persistence, `Referrer-Policy: no-referrer`, `Cache-Control: no-store`, no PDF download, tidak memuat NIM/NIP/private metadata, rate limit yang tidak menyebabkan surat sah ikut terkunci.
- **Insiden**: request berulang dapat mendapat `429`/cooldown/block sumber; bocor terkonfirmasi -> cabut credential terpapar dan hentikan penerbitan via key itu, **jangan** otomatis membatalkan semua surat issued atau melock seluruh layanan.
- **PDF ingestion**: validasi file size, MIME, signature/parse, sanitasi nama dan path, pemrosesan PDF dalam isolasi bila memungkinkan, job timeout & memory limits, pemisahan staging/private final, backup encrypted, audit perubahan.
- **Audit**: append-only secara logis, akses admin terbatas, redaksi data sensitif, tanpa raw token, kunci API atau isi PDF di log.
- **Keamanan pengembangan**: jangan menjalankan dev server/Vite/Laragon publik, binding `0.0.0.0`, tunnel atau port forwarding tanpa izin eksplisit. Jangan migrasi database produksi, `migrate:fresh`, `db:wipe`, atau git push tanpa instruksi.

## 11. Halaman verifikasi publik (UI v1.3)

- Mobile-first, formal institusional; header logo institusi, `KEMENTERIAN AGAMA REPUBLIK INDONESIA`, nama `Infor-Arsip`, `Program Studi Informatika`, `UIN Sultan Maulana Hasanuddin Banten`.
- Palet: abu lembut `#E5E7EB`, navy `#173E65`, gold `#E6B443`, kartu putih.
- Judul `Validasi Dokumen`; subjudul `Informasi registrasi dan persetujuan dokumen resmi.`.
- Status sah: `Dokumen Terdaftar dan Berlaku` + `Telah memperoleh persetujuan resmi Kaprodi`.
- **Data publik yang boleh**: nama pemohon, nomor surat, jenis `Surat Magang`, nama Kaprodi, jabatan Kaprodi, prodi/fakultas/institusi, **tanggal** persetujuan tanpa jam.
- **Jangan tampilkan/return dari API publik**: NIM, NIP, perusahaan/alamat tujuan, semester/periode magang, PDF, hash lengkap, kredensial, data approval internal, isi surat, atau log audit.
- Status revoked terlihat jelas dan tidak memberi kesan masih berlaku. CTA `Cek Dokumenmu` untuk verifikasi surat lain.
- QR bukan bukti bahwa salinan PDF yang dipindai identik. Saat perlu pembuktian salinan, buat mekanisme pemeriksaan hash file terpisah yang terautentikasi, di luar MVP.

## 12. Tahapan implementasi khusus Infor-Arsip

### Fase 0 — Persiapan aman
- Buat repositori Laravel baru, periksa Git status dan environment, konfigurasi PostgreSQL di lokal/test, `.env.example` tanpa secret, dependency PDF/QR berlisensi layak. Tidak buka port tanpa izin.
- Dokumentasikan koordinat QR setelah mengukur contoh PDF surat magang resmi.

### Fase 1 — Fondasi & database
- Migrations, model, relasi, constraint unik dan indeks PostgreSQL untuk `users`, `integrated_applications`, `documents`, `document_approvals`, `issuance_attempts`, `webhook_deliveries`, `audit_logs`, `security_events`.
- Seed/provision **satu akun Admin** aman tanpa password default hardcoded; auth middleware dan private storage.

### Fase 2 — API registrasi dan verifikasi approval
- Service token auth/authorization, `POST issue`, idempotency, validasi PDF, private staging, job queue, verifikasi `verify-approval` ke MBKM, state machine.

### Fase 3 — Proses PDF, QR, dan finalisasi
- Buat token QR, fixed-coordinate placement, proses PDF, hash final, immutable private final, atomic state transition, cleanup kegagalan, rekonsiliasi unknown.

### Fase 4 — Distribusi asinkron ke MBKM
- Webhook signed timestamp, delivery retry, status endpoint idempotency, private download, pemeriksaan kepemilikan aplikasi; test MBKM mock.

### Fase 5 — Admin dan publik
- Dashboard, daftar/penelusuran arsip, preview privat, revoke dengan alasan, audit log, security events; halaman verifikasi publik UI v1.3.

### Fase 6 — Hardening dan staging
- Unit/feature tests, Postgres test DB terisolasi, parallel issuance, multi-source replay, hash mismatch, storage failure, callback delivery failure, PDF layout tests, SSRF check, rate limiting, auth/IDOR, revoke, regression; E2E dengan staging MBKM saat dua aplikasi siap.

## 13. Acceptance criteria sebelum dianggap siap staging

- [ ] Hanya surat magang diterima; jenis lain `422`.
- [ ] Akun internal hanya satu Admin, tanpa registrasi publik.
- [ ] Admin dapat melihat seluruh arsip dan **hanya Admin** bisa mencabut surat dengan alasan wajib dan audit.
- [ ] API menolak token invalid, revoked, out-of-scope, dan permintaan lintas aplikasi.
- [ ] Infor-Arsip menolak approval MBKM palsu, approval prodi salah, hash PDF awal berbeda, atau approval yang sudah consumed.
- [ ] QR selalu pada posisi tetap yang telah disetujui; tidak menimpa nama/jabatan Kaprodi.
- [ ] Token QR acak kuat, hanya hash tersimpan di DB; public API tidak mengekspos data privat.
- [ ] Final PDF disimpan privat dan hash SHA-256 tepat; status `issued` hanya setelah commit aman.
- [ ] Dua request serentak dengan key sama hanya menghasilkan satu issued document.
- [ ] Timeout dibedakan dari kegagalan definitif; staging dibersihkan hanya untuk kegagalan definitif.
- [ ] Webhook retry tidak membuat dokumen ganda; status endpoint dan unduh privat berjalan.
- [ ] Revoke menampilkan status publik tercabut tetapi tetap menyimpan PDF final dan audit.
- [ ] Pengujian PostgreSQL staging + MBKM MySQL staging dilakukan tanpa mengekspos port publik tanpa izin.
- [ ] Bukti uji dan laporan perubahan per file tersedia (PASS/FAIL/NOT TESTED).

## 14. Hal yang masih memerlukan nilai konfigurasi/konfirmasi teknis

Bukan keputusan scope yang menghalangi memulai coding, tetapi **tidak boleh diarang**:

- Domain resmi dan sertifikat TLS Infor-Arsip; endpoint MBKM staging yang dapat diakses secara aman.
- X/Y halaman posisi QR final berdasarkan contoh PDF nyata, sistem koordinat parser, validasi A4/letter/multi-page.
- Ukuran maksimum PDF yang disepakati, format nomor surat dan kode prodi yang digunakan di MBKM.
- Kebijakan backup/retensi arsip, tata cara recovery satu akun Admin, dan jadwal rotasi rahasia.
- Kontrak webhook revocation notification bila MBKM ingin mengubah status tampilan surat setelah Admin Infor-Arsip mencabutnya.

## 15. Instruksi untuk Antigravity / AI coding agent

1. **Ini dokumen aplikasi Infor-Arsip**. Jangan mengubah source code MBKM dari repositori Infor-Arsip. Perlakukan `pondasi_integrasi.md` sebagai acuan lintas sistem, laporan MBKM sebagai klaim yang perlu dikonfirmasi ketika integrasi diuji.
2. Mulai dari audit struktur repositori jika sudah ada; bila belum, bangun fondasi Laravel + PostgreSQL mengikuti fase secara bertahap. **Jangan mengklaim fitur dibuat sampai benar-benar ada kode dan tesnya.**
3. Implementasikan MVP satu jenis `surat_magang`, **satu akun Admin**. Jangan menambahkan multi-role atau banyak dokumen hanya karena skema dapat diperluas.
4. Jangan memalsukan domain, identitas, dokumen, atau kredensial produksi. Gunakan dummy hanya di fixtures/test yang ditandai jelas.
5. Semua tindakan eksternal yang berisiko (port, tunnel, koneksi produksi, migrasi produksi, push, data nyata) membutuhkan izin eksplisit.
6. Buat dokumentasi `docs/implementasi-infor-arsip/` berisi `01_AUDIT_FONDASI.md`, `02_CHANGELOG.md`, `03_HASIL_TESTING.md`, `04_KONTRAK_API.md`, dan `05_STATUS_IMPLEMENTASI.md` dengan status bukti nyata, bukan persentase tak berdasar.
7. Sebelum selesai per fase: cek Git diff, test relevan, audit secret, rollback aman, serta beri daftar `DONE`, `PENDING`, `BLOCKED`.

---

**Inti keputusan produk:** Infor-Arsip menerbitkan dan menyimpan **surat magang ber-QR**, menampilkan validasi publik, serta menyediakan **satu akun Admin** untuk melihat seluruh arsip dan melakukan pencabutan yang tercatat. MBKM tetap memegang workflow persetujuan Kaprodi dan pengunduhan mahasiswa. Tidak ada scope lain yang dibutuhkan untuk MVP.
