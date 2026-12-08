<?php

namespace App\Http\Controllers\Api;

use App\Enums\IssuanceState;
use App\Http\Controllers\Controller;
use App\Http\Requests\IssueDocumentRequest;
use App\Jobs\ProcessDocumentIssuanceJob;
use App\Models\Document;
use App\Models\IssuanceAttempt;
use App\Services\AuditService;
use App\Services\DocumentStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DocumentIssuanceController extends Controller
{
    /**
     * IA-01: Menerima berkas PDF awal dan mendaftarkan transaksi penerbitan dokumen resmi.
     * Endpoint: POST /api/v1/documents/issue
     */
    public function issue(
        IssueDocumentRequest $request,
        DocumentStorageService $storageService,
        AuditService $auditService
    ): JsonResponse {
        $app = $request->attributes->get('authenticated_application');
        $file = $request->file('file');

        // 1. Validasi Magic Bytes PDF (%PDF-) untuk mencegah MIME spoofing
        $handle = fopen($file->getRealPath(), 'rb');
        $magicBytes = fread($handle, 5);
        fclose($handle);

        if ($magicBytes !== '%PDF-') {
            return response()->json([
                'error' => 'ERR_INVALID_PDF',
                'message' => 'Berkas yang diunggah bukan format PDF yang valid (magic bytes mismatch).',
            ], 422);
        }

        // 2. Validasi Integritas SHA-256 berkas fisik terhadap preliminary_pdf_hash
        $computedHash = hash_file('sha256', $file->getRealPath());
        if (!hash_equals(strtolower($request->preliminary_pdf_hash), strtolower($computedHash))) {
            return response()->json([
                'error' => 'ERR_PDF_HASH_MISMATCH',
                'message' => 'Hash SHA-256 berkas fisik tidak cocok dengan metadata preliminary_pdf_hash yang dikirim.',
            ], 422);
        }

        // 3. Komputasi Request Fingerprint untuk Idempotensi
        $fingerprintPayload = $request->except(['file']);
        $fingerprintPayload['file_hash'] = $computedHash;
        ksort($fingerprintPayload);
        $requestFingerprint = hash('sha256', json_encode($fingerprintPayload));

        $idempotencyKey = $request->header('Idempotency-Key');

        // 4. Eksekusi Transaksi Database & Penegakan Idempotensi / Konkurensi
        $attempt = DB::transaction(function () use (
            $app,
            $idempotencyKey,
            $requestFingerprint,
            $request,
            $computedHash,
            $file,
            $storageService,
            $auditService
        ) {
            // Cek apakah transaksi dengan idempotency key yang sama sudah ada untuk aplikasi ini
            $existing = IssuanceAttempt::where('application_id', $app->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                // Skenario A: Replay identik (fingerprint cocok) -> kembalikan transaksi yang sama
                if (hash_equals($existing->request_fingerprint, $requestFingerprint)) {
                    return $existing;
                }

                // Skenario B: Konflik idempotensi (fingerprint beda) -> lempar exception 409
                abort(response()->json([
                    'error' => 'ERR_IDEMPOTENCY_CONFLICT',
                    'message' => 'Idempotency-Key telah digunakan dengan isi permohonan yang berbeda.',
                ], 409));
            }

            // Cegah penggunaan ulang approval_ref yang sudah pernah diterbitkan menjadi surat resmi
            $alreadyIssued = Document::where('application_id', $app->id)
                ->where('approval_ref', $request->approval_ref)
                ->exists();

            if ($alreadyIssued) {
                abort(response()->json([
                    'error' => 'ERR_APPROVAL_ALREADY_USED',
                    'message' => 'Persetujuan Kaprodi (approval_ref) ini sudah pernah diterbitkan menjadi dokumen resmi.',
                ], 422));
            }

            $attemptId = Str::uuid()->toString();
            $stagingRelativePath = $storageService->getStagingPath($attemptId);

            // Simpan berkas fisik ke private storage staging (tidak dapat diakses publik)
            $storageService->storeStagingPdf($attemptId, file_get_contents($file->getRealPath()));

            $newAttempt = new IssuanceAttempt([
                'id' => $attemptId,
                'application_id' => $app->id,
                'source_document_id' => $request->source_document_id,
                'approval_ref' => $request->approval_ref,
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $requestFingerprint,
                'state' => IssuanceState::RECEIVED,
                'payload' => array_merge($request->except(['file']), [
                    'preliminary_pdf_hash' => $computedHash,
                    'staging_path' => $stagingRelativePath,
                ]),
            ]);
            $newAttempt->save();

            $auditService->log(
                eventType: 'document.issuance_requested',
                actorType: 'application',
                actorId: $app->id,
                issuanceAttemptId: $newAttempt->id,
                context: [
                    'source_document_id' => $newAttempt->source_document_id,
                    'approval_ref' => $newAttempt->approval_ref,
                    'idempotency_key' => $newAttempt->idempotency_key,
                ]
            );

            // Dispatch background queue job untuk verifikasi silang MBKM
            ProcessDocumentIssuanceJob::dispatch($newAttempt->id);

            return $newAttempt;
        });

        // 5. Kembalikan Respons Kontrak 202 Accepted
        return response()->json([
            'status' => 'processing',
            'message' => 'Permintaan penerbitan dokumen diterima dan sedang diproses dalam antrean.',
            'document_id' => (string) ($attempt->document_id ?: $attempt->id),
            'idempotency_key' => (string) $attempt->idempotency_key,
            'state' => $attempt->state->value,
            'created_at' => $attempt->created_at->toIso8601String(),
        ], 202);
    }

    /**
     * IA-02: Rekonsiliasi status penerbitan berdasarkan Idempotency-Key.
     * Endpoint: GET /api/v1/documents/by-idempotency/{key}/status
     */
    public function statusByIdempotency(string $key, Request $request): JsonResponse
    {
        if (!Str::isUuid($key)) {
            return response()->json([
                'error' => 'ERR_BAD_REQUEST',
                'message' => 'Parameter idempotency_key harus berupa format UUID yang valid.',
            ], 400);
        }

        $app = $request->attributes->get('authenticated_application');

        $attempt = IssuanceAttempt::with('document')
            ->where('application_id', $app->id)
            ->where('idempotency_key', $key)
            ->first();

        if (!$attempt) {
            return response()->json([
                'error' => 'ERR_NOT_FOUND',
                'message' => 'Transaksi penerbitan dengan Idempotency-Key tersebut tidak ditemukan.',
            ], 404);
        }

        if ($attempt->document?->isRevoked()) {
            return response()->json([
                'status' => 'failed',
                'failure_code' => 'ERR_DOCUMENT_REVOKED',
                'failure_reason' => 'Dokumen resmi telah dicabut.',
            ]);
        }

        if ($attempt->state === IssuanceState::ISSUED && $attempt->document) {
            return response()->json([
                'status' => 'issued',
                'idempotency_key' => (string) $attempt->idempotency_key,
                'document_id' => (string) $attempt->document->id,
                'final_pdf_sha256' => $attempt->document->final_pdf_sha256,
                'issued_at' => $attempt->document->issued_at?->toIso8601String(),
                'download_endpoint' => "/api/v1/documents/{$attempt->document->id}/download",
            ], 200);
        }

        if ($attempt->state === IssuanceState::FAILED) {
            return response()->json([
                'status' => 'failed',
                'idempotency_key' => (string) $attempt->idempotency_key,
                'failure_code' => $attempt->failure_code,
                'failure_reason' => $attempt->failure_reason,
            ], 200);
        }

        if ($attempt->state === IssuanceState::UNKNOWN) {
            return response()->json([
                'status' => 'unknown',
                'idempotency_key' => (string) $attempt->idempotency_key,
                'message' => 'Status penerbitan memerlukan rekonsiliasi jaringan dengan MBKM.',
            ], 200);
        }

        return response()->json([
            'status' => 'processing',
            'idempotency_key' => (string) $attempt->idempotency_key,
            'message' => 'Dokumen sedang dalam antrean pemrosesan stempel QR.',
        ], 200);
    }

    /**
     * IA-03: Mengunduh berkas PDF resmi final bertanda tangan QR.
     * Endpoint: GET /api/v1/documents/{documentId}/download
     */
    public function downloadDocument(
        Request $request,
        string $documentId,
        DocumentStorageService $storageService
    ) {
        $app = $request->attributes->get('authenticated_application');

        $document = Document::where('id', $documentId)
            ->where('application_id', $app->id)
            ->first();

        if (!$document) {
            return response()->json([
                'error' => 'ERR_DOCUMENT_NOT_FOUND',
                'message' => 'Dokumen resmi tidak ditemukan atau Anda tidak memiliki hak akses.',
            ], 404);
        }

        if ($document->isRevoked()) {
            return response()->json(['error' => 'ERR_DOCUMENT_REVOKED'], 410);
        }

        $absolutePath = $storageService->getAbsolutePath($document->final_pdf_path);
        if (!file_exists($absolutePath)) {
            return response()->json([
                'error' => 'ERR_FILE_NOT_FOUND',
                'message' => 'Berkas fisik PDF resmi tidak ditemukan di penyimpanan privat server.',
            ], 404);
        }

        $fileName = 'Surat_Resmi_' . Str::slug($document->document_number ?: $document->source_document_id) . '.pdf';

        return response()->download($absolutePath, $fileName, [
            'Content-Type' => 'application/pdf',
            'X-Document-SHA256' => $document->final_pdf_sha256,
            'Cache-Control' => 'no-cache, no-store, private',
        ]);
    }
}
