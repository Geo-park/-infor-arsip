<?php

namespace App\Services;

use App\Enums\WebhookState;
use App\Models\Document;
use App\Models\IssuanceAttempt;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WebhookDispatcherService
{
    /**
     * Mengirimkan notifikasi webhook penerbitan dokumen resmi ke sistem MBKM.
     */
    public function dispatchDocumentPublished(
        IssuanceAttempt $attempt,
        Document $document,
        string $qrToken,
        string $finalPdfBinary
    ): bool {
        $application = $attempt->application;
        if (!$application || blank($application->webhook_url)) {
            Log::info("WebhookDispatcher: Aplikasi [{$attempt->application_id}] tidak memiliki webhook_url terdaftar. Melewati pengiriman.");
            return false;
        }

        $qrVerificationUrl = url('/v/' . $qrToken);

        $payload = [
            'event' => 'document.published',
            'event_id' => (string) Str::uuid(),
            'document_id' => (string) $document->id,
            'source_document_id' => $attempt->source_document_id,
            'approval_ref' => $attempt->approval_ref,
            'idempotency_key' => (string) $attempt->idempotency_key,
            'final_pdf_sha256' => $document->final_pdf_sha256,
            'final_pdf_hash' => $document->final_pdf_sha256,
            'qr_token' => $qrToken,
            'qr_verification_url' => $qrVerificationUrl,
            'final_pdf_base64' => base64_encode($finalPdfBinary),
            'issued_at' => $document->issued_at?->toIso8601String() ?? now()->toIso8601String(),
        ];

        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $secret = $application->getDecryptedWebhookSecret();
        if (blank($secret)) {
            Log::warning("WebhookDispatcher: Rahasia webhook tidak tersedia untuk aplikasi [{$application->id}].");
            return false;
        }
        $signature = hash_hmac('sha256', $rawBody, $secret);

        $delivery = WebhookDelivery::create([
            'issuance_attempt_id' => $attempt->id,
            'event_id' => $payload['event_id'],
            'event_type' => 'document.published',
            'state' => WebhookState::PENDING,
            'attempt_count' => 1,
            'last_error_code' => null,
            'last_error_message' => null,
            'next_attempt_at' => null,
        ]);

        try {
            $response = Http::withHeaders([
                'X-Infor-Arsip-Signature' => $signature,
                'X-Infor-Arsip-Timestamp' => $timestamp,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])->timeout(10)->withBody($rawBody, 'application/json')->post($application->webhook_url);

            if ($response->successful()) {
                $delivery->update(['state' => WebhookState::DELIVERED]);
                Log::info("WebhookDispatcher: Berhasil mengirim webhook published ke [{$application->webhook_url}] untuk dokumen [{$document->id}].");
                return true;
            }

            $delivery->update([
                'state' => WebhookState::FAILED,
                'last_error_code' => (string) $response->status(),
                'last_error_message' => Str::limit($response->body(), 500),
            ]);

            Log::warning("WebhookDispatcher: MBKM merespons error [{$response->status()}] saat menerima webhook: " . Str::limit($response->body(), 200));
            return false;
        } catch (\Throwable $e) {
            $delivery->update([
                'state' => WebhookState::FAILED,
                'last_error_code' => 'EXCEPTION',
                'last_error_message' => Str::limit($e->getMessage(), 500),
            ]);

            Log::error("WebhookDispatcher: Gagal mengirim webhook ke [{$application->webhook_url}]: {$e->getMessage()}");
            return false;
        }
    }
}
