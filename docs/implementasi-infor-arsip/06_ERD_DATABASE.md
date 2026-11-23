# SPESIFIKASI ENTITY RELATIONSHIP DIAGRAM (ERD) & SKEMA POSTGRESQL
## Arsitektur Basis Data Infor-Arsip (Fase 1 — Versi 1.0)

**Sistem:** Infor-Arsip (Otoritatif Arsip Surat Magang)  
**Database Engine:** PostgreSQL 13 / 18 (Driver `pdo_pgsql`)  
**Tanggal Rilis:** 23 November 2026  
**Status:** Diterapkan & Tervalidasi di Basis Data `infor_arsip_dev` & `infor_arsip_testing`  

---

## 1. DIAGRAM RELASI ENTITAS (MERMAID ERD)

```mermaid
erDiagram
    USERS ||--o{ DOCUMENTS : "revokes (audit)"
    INTEGRATED_APPLICATIONS ||--o{ DOCUMENTS : "issues_for"
    INTEGRATED_APPLICATIONS ||--o{ ISSUANCE_ATTEMPTS : "dispatches"
    INTEGRATED_APPLICATIONS ||--o{ SECURITY_EVENTS : "associated_with"
    DOCUMENTS ||--|| DOCUMENT_APPROVALS : "backed_by (1:1)"
    DOCUMENTS o|--o{ ISSUANCE_ATTEMPTS : "realized_by"
    ISSUANCE_ATTEMPTS ||--o{ WEBHOOK_DELIVERIES : "triggers"
    DOCUMENTS o|--o{ AUDIT_LOGS : "audited"
    ISSUANCE_ATTEMPTS o|--o{ AUDIT_LOGS : "audited"

    USERS {
        uuid id PK
        string name
        string email UK
        string password
        boolean is_active
        timestamp last_login_at
        timestamp created_at
        timestamp updated_at
    }

    INTEGRATED_APPLICATIONS {
        uuid id PK
        string code UK "mbkm"
        string name
        string credential_hash "sha256(raw_key)"
        text webhook_secret "encrypted"
        string webhook_url
        boolean is_active
        timestamp revoked_at
        timestamp last_used_at
        timestamp created_at
        timestamp updated_at
    }

    DOCUMENTS {
        uuid id PK
        uuid application_id FK
        string source_document_id
        string approval_ref
        uuid idempotency_key
        string document_number
        string document_type "surat_magang"
        string applicant_name
        string applicant_reference
        char verification_token_hash UK "sha256(qr_token)"
        string final_pdf_path
        char final_pdf_sha256
        string status "issued | revoked"
        timestamp issued_at
        timestamp revoked_at
        uuid revoked_by_user_id FK
        text revocation_reason
        timestamp created_at
        timestamp updated_at
    }

    DOCUMENT_APPROVALS {
        uuid id PK
        uuid document_id FK,UK "1:1"
        string source_approval_id
        string approver_name
        string approver_title
        string organization
        string department
        timestamp approved_at
        char preliminary_pdf_sha256
        timestamp created_at
        timestamp updated_at
    }

    ISSUANCE_ATTEMPTS {
        uuid id PK
        uuid application_id FK
        string source_document_id
        string approval_ref
        uuid idempotency_key
        char request_fingerprint "sha256(payload)"
        uuid document_id FK "nullable"
        string state "received | processing | issued | failed | unknown"
        string failure_code
        text failure_reason
        timestamp failed_at
        timestamp created_at
        timestamp updated_at
    }

    WEBHOOK_DELIVERIES {
        uuid id PK
        uuid issuance_attempt_id FK
        uuid event_id
        string event_type "document.published | document.failed"
        string state "pending | delivered | retrying | failed"
        int attempt_count
        string last_error_code
        text last_error_message
        timestamp next_attempt_at
        timestamp created_at
        timestamp updated_at
    }

    AUDIT_LOGS {
        uuid id PK
        string actor_type "admin | application | system"
        string actor_id
        uuid document_id FK "nullable"
        uuid issuance_attempt_id FK "nullable"
        string event_type
        jsonb context_sanitized
        string ip_address
        text user_agent
        timestamp created_at
    }

    SECURITY_EVENTS {
        uuid id PK
        uuid application_id FK "nullable"
        string category "unauthorized | tampering | brute_force | ssrf_attempt | replay"
        string severity "low | medium | high | critical"
        string source_fingerprint
        string action_taken
        timestamp resolved_at
        timestamp created_at
    }
```

---

## 2. DETAIL TABEL, CONSTRAINT, & INDEKS

### 2.1. Tabel `users`
- **Tujuan:** Menyimpan tepat 1 akun Administrator operasional.
- **Constraints:**
  - `PRIMARY KEY (id)` (UUID)
  - `UNIQUE (email)`
- **Proteksi Aplikasi:** Event listener Eloquent `creating` menolak pembuatan record jika `User::count() >= 1`.

### 2.2. Tabel `integrated_applications`
- **Tujuan:** Menyimpan identitas dan kredensial sistem mitra MBKM.
- **Constraints:**
  - `PRIMARY KEY (id)` (UUID)
  - `UNIQUE (code)`
- **Keamanan Kredensial:** API key mentah **tidak disimpan**; hanya hash SHA-256 tersimpan di `credential_hash`. Secret webhook disimpan dalam bentuk terenkripsi (`Crypt::encryptString`).

### 2.3. Tabel `documents`
- **Tujuan:** Master arsip resmi final. **Hanya dokumen yang telah terbit (`issued`) yang tersimpan di sini.**
- **Constraints & Indeks:**
  - `PRIMARY KEY (id)` (UUID)
  - `FOREIGN KEY (application_id) REFERENCES integrated_applications(id) ON DELETE RESTRICT`
  - `FOREIGN KEY (revoked_by_user_id) REFERENCES users(id) ON DELETE SET NULL`
  - `UNIQUE (application_id, source_document_id)` (Nama indeks: `uq_documents_app_source`)
  - `UNIQUE (application_id, approval_ref)` (Nama indeks: `uq_documents_app_approval`)
  - `UNIQUE (verification_token_hash)` (Pencarian cepat saat scan QR publik)
  - `INDEX (idempotency_key)`
  - `INDEX (status)`
- **Proteksi Arsip:** Event listener Eloquent `deleting` memblokir mutlak penghapusan arsip resmi.

### 2.4. Tabel `document_approvals`
- **Tujuan:** Metadata persetujuan Kaprodi yang disahkan dari sistem MBKM.
- **Constraints:**
  - `PRIMARY KEY (id)` (UUID)
  - `FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE RESTRICT`
  - `UNIQUE (document_id)` (Relasi 1:1 ketat)

### 2.5. Tabel `issuance_attempts`
- **Tujuan:** Menangani siklus hidup penerbitan asinkron, idempotensi, dan rekonsiliasi.
- **Constraints & Indeks:**
  - `PRIMARY KEY (id)` (UUID)
  - `FOREIGN KEY (application_id) REFERENCES integrated_applications(id) ON DELETE RESTRICT`
  - `FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE RESTRICT` (Nullable)
  - `UNIQUE (application_id, idempotency_key)` (Nama indeks: `uq_issuance_app_idempotency`)
  - `INDEX (state)`
  - `INDEX (approval_ref)`

### 2.6. Tabel `webhook_deliveries`
- **Tujuan:** Mencatat antrean dan riwayat pengiriman callback notifikasi webhook ke MBKM.
- **Constraints & Indeks:**
  - `PRIMARY KEY (id)` (UUID)
  - `FOREIGN KEY (issuance_attempt_id) REFERENCES issuance_attempts(id) ON DELETE CASCADE`
  - `INDEX (state, next_attempt_at)` (Optimasi polling antrean pengiriman ulang)

### 2.7. Tabel `audit_logs`
- **Tujuan:** Jejak rekam permanen (append-only) seluruh aksi sistem.
- **Constraints & Indeks:**
  - `PRIMARY KEY (id)` (UUID)
  - `FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE SET NULL`
  - `FOREIGN KEY (issuance_attempt_id) REFERENCES issuance_attempts(id) ON DELETE SET NULL`
  - `INDEX (event_type, created_at)`
- **Proteksi Immutability:** Event listener Eloquent `updating` dan `deleting` memblokir pengubahan atau penghapusan log audit.

### 2.8. Tabel `security_events`
- **Tujuan:** Pencatatan insiden keamanan, mitigasi serangan, throttling, dan deteksi anomali.
- **Constraints & Indeks:**
  - `PRIMARY KEY (id)` (UUID)
  - `FOREIGN KEY (application_id) REFERENCES integrated_applications(id) ON DELETE SET NULL`
  - `INDEX (category, severity)`
