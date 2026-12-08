<?php

namespace App\Jobs;

use App\Enums\IssuanceState;
use App\Models\Document;
use App\Models\DocumentApproval;
use App\Models\IssuanceAttempt;
use App\Services\AuditService;
use App\Services\DocumentStorageService;
use App\Services\MbkmVerificationService;
use App\Services\PdfStampingService;
use App\Services\QrGeneratorService;
use App\Services\WebhookDispatcherService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessDocumentIssuanceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Jumlah percobaan maksimal sebelum job dinyatakan gagal permanen.
     */
    public int $tries = 3;

    /**
     * Waktu tunggu (detik) antar percobaan ulang.
     */
    public int $backoff = 5;

    public function __construct(
        public string $attemptId
    ) {}

    /**
     * Eksekusi antrean proses verifikasi dan penerbitan dokumen.
     */
    public function handle(
        MbkmVerificationService $mbkmService,
        DocumentStorageService $storageService,
        AuditService $auditService,
        ?QrGeneratorService $qrGenerator = null,
        ?PdfStampingService $stampingService = null,
        ?WebhookDispatcherService $webhookDispatcher = null
    ): void {
        $qrGenerator ??= app(QrGeneratorService::class);
        $stampingService ??= app(PdfStampingService::class);
        $webhookDispatcher ??= app(WebhookDispatcherService::class);

        $attempt = DB::transaction(function () {
            return IssuanceAttempt::where('id', $this->attemptId)
                ->lockForUpdate()
                ->first();
        });

        if (!$attempt) {
            Log::warning("ProcessDocumentIssuanceJob: IssuanceAttempt [{$this->attemptId}] tidak ditemukan.");
            return;
        }

        // Cegah eksekusi ulang pada transaksi yang sudah selesai atau gagal definitif
        if (in_array($attempt->state, [IssuanceState::ISSUED, IssuanceState::FAILED], true)) {
            Log::info("ProcessDocumentIssuanceJob: IssuanceAttempt [{$this->attemptId}] sudah dalam state akhir [{$attempt->state->value}]. Melewati antrean.");
            return;
        }

        // Transisi ke PROCESSING
        $attempt->markProcessing();

        $auditService->log(
            eventType: 'document.verification_started',
            actorType: 'system',
            issuanceAttemptId: $attempt->id,
            context: [
                'approval_ref' => $attempt->approval_ref,
                'source_document_id' => $attempt->source_document_id,
            ]
        );

        // 1. Verifikasi keputusan persetujuan Kaprodi ke backend MBKM
        $verification = $mbkmService->verifyApproval($attempt);

        if ($verification['success']) {
            // Verifikasi berhasil: Catat log audit
            $auditService->log(
                eventType: 'document.mbkm_verified',
                actorType: 'system',
                issuanceAttemptId: $attempt->id,
                context: [
                    'approval_ref' => $attempt->approval_ref,
                    'mbkm_response' => $verification['data'] ?? [],
                ]
            );

            // Jika Fase 3 aktif (Penerbitan QR, Stempel PDF & Webhook):
            if (config('infor_arsip.phase_3_enabled', false)) {
                $this->executePhase3Issuance(
                    $attempt,
                    $storageService,
                    $auditService,
                    $qrGenerator,
                    $stampingService,
                    $webhookDispatcher
                );
                return;
            }

            Log::info("ProcessDocumentIssuanceJob: IssuanceAttempt [{$this->attemptId}] berhasil diverifikasi MBKM. Siap untuk Fase 3.");
            return;
        }

        // 2. Kegagalan Definitif dari MBKM (Approval invalid / Hash mismatch / ditolak)
        if ($verification['definitive'] ?? false) {
            $code = $verification['code'] ?? 'ERR_APPROVAL_INVALID';
            $reason = $verification['message'] ?? 'Persetujuan Kaprodi tidak sah di sistem MBKM.';

            $attempt->markFailed($code, $reason);

            // Bersihkan file staging karena transaksi gagal permanen
            $storageService->deleteStagingPdf($attempt->id);

            $auditService->log(
                eventType: 'document.issuance_failed',
                actorType: 'system',
                issuanceAttemptId: $attempt->id,
                context: [
                    'failure_code' => $code,
                    'failure_reason' => $reason,
                ]
            );

            Log::warning("ProcessDocumentIssuanceJob: IssuanceAttempt [{$this->attemptId}] gagal definitif: {$reason}");
            return;
        }

        // 3. Kegagalan Sementara (Network timeout / Transient 5xx)
        // Jangan tandai failed permanen; set state ke UNKNOWN untuk rekonsiliasi atau retry antrean
        $attempt->markUnknown();

        $auditService->log(
            eventType: 'document.issuance_transient_failure',
            actorType: 'system',
            issuanceAttemptId: $attempt->id,
            context: [
                'error' => $verification['message'] ?? 'Transient failure',
            ]
        );

        Log::warning("ProcessDocumentIssuanceJob: IssuanceAttempt [{$this->attemptId}] mengalami transient failure: " . ($verification['message'] ?? ''));

        // Lempar exception agar queue worker mencoba kembali jika attempts < tries
        throw new Exception("MBKM Verification transient failure: " . ($verification['message'] ?? 'Unknown error'));
    }

    /**
     * Eksekusi alur Fase 3: Generasi token QR, stempel biner PDF, penyimpanan arsip resmi, dan webhook.
     */
    protected function executePhase3Issuance(
        IssuanceAttempt $attempt,
        DocumentStorageService $storageService,
        AuditService $auditService,
        QrGeneratorService $qrGenerator,
        PdfStampingService $stampingService,
        WebhookDispatcherService $webhookDispatcher
    ): void {
        // 1. Generate token QR 256-bit acak URL-safe
        $qrToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $qrToken);
        $qrUrl = url('/v/' . $qrToken);

        // 2. Render PNG biner dari QR Code
        $qrPng = $qrGenerator->renderPng($qrUrl);

        // 3. Stempel QR Code ke atas PDF awal
        $stagingPath = $storageService->getStagingPath($attempt->id);
        $stagingAbsolutePath = $storageService->getAbsolutePath($stagingPath);
        $finalPdfBinary = $stampingService->stampQr($stagingAbsolutePath, $qrPng);

        // 4. Generate UUID dokumen resmi dan simpan ke private storage
        $documentId = (string) Str::uuid();
        $finalPdfPath = $storageService->storeFinalPdf($documentId, $finalPdfBinary);
        $finalPdfSha256 = hash('sha256', $finalPdfBinary);

        // 5. Simpan record Dokumen Resmi dalam transaksi database PostgreSQL
        $payload = $attempt->payload ?? [];

        $document = DB::transaction(function () use ($documentId, $attempt, $payload, $tokenHash, $finalPdfPath, $finalPdfSha256) {
            $doc = Document::create([
                'id' => $documentId,
                'application_id' => $attempt->application_id,
                'source_document_id' => $attempt->source_document_id,
                'approval_ref' => $attempt->approval_ref,
                'idempotency_key' => $attempt->idempotency_key,
                'document_number' => $payload['document_number'] ?? $attempt->source_document_id,
                'document_type' => 'surat_magang',
                'applicant_name' => $payload['applicant_name'] ?? 'Mahasiswa',
                'applicant_reference' => $payload['applicant_reference'] ?? null,
                'verification_token_hash' => $tokenHash,
                'final_pdf_path' => $finalPdfPath,
                'final_pdf_sha256' => $finalPdfSha256,
                'status' => 'issued',
                'issued_at' => now(),
            ]);

            DocumentApproval::create([
                'document_id' => $doc->id,
                'source_approval_id' => $attempt->approval_ref,
                'approver_name' => $payload['approver_name'] ?? 'Ketua Program Studi',
                'approver_title' => $payload['approver_title'] ?? 'Ketua Program Studi',
                'organization' => $payload['organization'] ?? 'Fakultas Sains dan Teknologi',
                'department' => $payload['department'] ?? 'Program Studi',
                'approved_at' => $payload['approved_at'] ?? now(),
                'preliminary_pdf_sha256' => $payload['preliminary_pdf_hash'] ?? $attempt->request_fingerprint,
            ]);

            $attempt->update([
                'document_id' => $doc->id,
                'state' => IssuanceState::ISSUED,
            ]);

            return $doc;
        });

        // 6. Hapus berkas sementara di staging
        $storageService->deleteStagingPdf($attempt->id);

        $auditService->log(
            eventType: 'document.issued',
            actorType: 'system',
            issuanceAttemptId: $attempt->id,
            context: [
                'document_id' => $document->id,
                'final_pdf_sha256' => $finalPdfSha256,
                'qr_token_hash' => $tokenHash,
            ]
        );

        Log::info("ProcessDocumentIssuanceJob: Dokumen resmi [{$document->id}] berhasil diterbitkan dengan status ISSUED.");

        // 7. Kirim Webhook notifikasi ke sistem MBKM
        $webhookDispatcher->dispatchDocumentPublished($attempt, $document, $qrToken, $finalPdfBinary);
    }
}
