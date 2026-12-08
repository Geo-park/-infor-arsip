<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Dokumen Resmi — Infor-Arsip</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #F8F9FA;
            color: #212529;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .verify-card {
            background: #FFFFFF;
            border-radius: 16px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.08);
            border: 1px solid #E9ECEF;
            max-width: 600px;
            width: 100%;
            overflow: hidden;
        }
        .verify-header {
            padding: 28px 24px 20px;
            text-align: center;
            border-bottom: 1px solid #F1F3F5;
        }
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 18px;
            border-radius: 99px;
            font-weight: 700;
            font-size: 0.95rem;
            margin-bottom: 16px;
        }
        .status-badge.valid {
            background-color: #E6F8F0;
            color: #0E8345;
            border: 1px solid #A3E7C9;
        }
        .status-badge.revoked {
            background-color: #FDF0ED;
            color: #C93B2B;
            border: 1px solid #F5C2BA;
        }
        .meta-list {
            padding: 24px;
        }
        .meta-row {
            display: flex;
            justify-content: space-between;
            padding: 10px 0;
            border-bottom: 1px dashed #E9ECEF;
            font-size: 0.92rem;
        }
        .meta-row:last-child {
            border-bottom: none;
        }
        .meta-label {
            color: #6C757D;
            font-weight: 500;
        }
        .meta-value {
            font-weight: 600;
            text-align: right;
            color: #1A2533;
        }
        .verify-footer {
            background-color: #F8F9FA;
            padding: 16px 24px;
            text-align: center;
            font-size: 0.8rem;
            color: #868E96;
            border-top: 1px solid #E9ECEF;
        }
    </style>
</head>
<body>
    <div class="verify-card">
        <div class="verify-header">
            @if($document->status->value === 'issued')
                <div class="status-badge valid">
                    <i class="bi bi-patch-check-fill"></i> DOKUMEN RESMI TERVERIFIKASI
                </div>
                <h4 class="fw-bold mb-1">Catatan Pengesahan Sah</h4>
                <p class="text-muted small mb-0">Dokumen telah disetujui resmi oleh otoritas Program Studi dan dicatat pada Infor-Arsip.</p>
            @else
                <div class="status-badge revoked">
                    <i class="bi bi-x-octagon-fill"></i> DOKUMEN TELAH DICABUT
                </div>
                <h4 class="fw-bold mb-1 text-danger">Dokumen Tidak Berlaku</h4>
                <p class="text-muted small mb-0">Dokumen ini telah dicabut kewenangannya oleh otoritas terkait.</p>
            @endif
        </div>

        <div class="meta-list">
            <div class="meta-row">
                <span class="meta-label">Nomor Dokumen</span>
                <span class="meta-value text-primary fw-bold">{{ $document->document_number }}</span>
            </div>
            <div class="meta-row">
                <span class="meta-label">Jenis Dokumen</span>
                <span class="meta-value">{{ ucwords(str_replace('_', ' ', $document->document_type->value)) }}</span>
            </div>
            <div class="meta-row">
                <span class="meta-label">Nama Pemohon</span>
                <span class="meta-value">{{ $document->applicant_name }}</span>
            </div>
            @if($document->documentApproval)
                <div class="meta-row">
                    <span class="meta-label">Program Studi</span>
                    <span class="meta-value">{{ $document->documentApproval->department }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">Fakultas / Instansi</span>
                    <span class="meta-value">{{ $document->documentApproval->organization }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">Disetujui Oleh</span>
                    <span class="meta-value">{{ $document->documentApproval->approver_name }} ({{ $document->documentApproval->approver_title }})</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">Tanggal Pengesahan</span>
                    <span class="meta-value">{{ $document->documentApproval->approved_at ? $document->documentApproval->approved_at->format('d F Y, H:i T') : '-' }}</span>
                </div>
            @endif
            @if($document->status->value === 'revoked' && $document->revoked_at)
                <div class="meta-row">
                    <span class="meta-label text-danger">Waktu Pencabutan</span>
                    <span class="meta-value text-danger">{{ $document->revoked_at->format('d F Y, H:i T') }}</span>
                </div>
            @endif
        </div>

        <div class="verify-footer">
            Sistem Arsip & Verifikasi Dokumen &copy; {{ date('Y') }} &mdash; Integritas Kriptografis SHA-256
        </div>
    </div>
</body>
</html>
