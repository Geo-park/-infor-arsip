<?php

namespace App\Services;

use App\Models\IssuanceAttempt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class MbkmVerificationService
{
    /**
     * Verifikasi keabsahan keputusan persetujuan Kaprodi ke backend MBKM Fakultas.
     * Mengikuti kontrak MB-01: POST {MBKM_ORIGIN}/api/v1/infor-arsip/verify-approval.
     *
     * @return array{success: bool, definitive: bool, code?: string, message?: string, data?: array}
     */
    public function verifyApproval(IssuanceAttempt $attempt): array
    {
        $origin = config('infor_arsip.mbkm.origin', 'http://localhost');
        $path = config('infor_arsip.mbkm.verify_approval_path', '/api/v1/infor-arsip/verify-approval');
        $serviceToken = config('infor_arsip.mbkm.service_token');
        $timeout = (int) config('infor_arsip.mbkm.timeout', 15);
        $retryTimes = (int) config('infor_arsip.mbkm.retry_times', 2);
        $retrySleep = (int) config('infor_arsip.mbkm.retry_sleep', 500);

        $url = rtrim($origin, '/') . '/' . ltrim($path, '/');
        $payload = $attempt->payload ?? [];
        $preliminaryHash = $payload['preliminary_pdf_hash'] ?? null;

        $requestBody = [
            'approval_ref' => $attempt->approval_ref,
            'source_document_id' => $attempt->source_document_id,
            'preliminary_pdf_hash' => $preliminaryHash,
        ];

        try {
            $req = Http::withToken($serviceToken)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->timeout($timeout);

            if ($retryTimes > 0) {
                $req->retry($retryTimes, $retrySleep, fn($exception) => $exception instanceof ConnectionException, throw: false);
            }

            $response = $req->post($url, $requestBody);

            if ($response->successful()) {
                $data = $response->json();
                $isValid = ($data['status'] ?? '') === 'valid' || ($data['valid'] ?? false) === true;

                if (!$isValid) {
                    return [
                        'success' => false,
                        'definitive' => true,
                        'code' => 'ERR_APPROVAL_INVALID',
                        'message' => $data['message'] ?? 'Persetujuan Kaprodi dinyatakan tidak sah oleh MBKM.',
                    ];
                }

                // Cocokkan identitas dokumen yang dikembalikan oleh MBKM
                $respRef = $data['approval_ref'] ?? null;
                $respSourceId = $data['source_document_id'] ?? null;

                if ($respRef && $respRef !== $attempt->approval_ref) {
                    return [
                        'success' => false,
                        'definitive' => true,
                        'code' => 'ERR_APPROVAL_MISMATCH',
                        'message' => 'approval_ref pada respons MBKM tidak cocok dengan permintaan.',
                    ];
                }

                if ($respSourceId && $respSourceId !== $attempt->source_document_id) {
                    return [
                        'success' => false,
                        'definitive' => true,
                        'code' => 'ERR_APPROVAL_MISMATCH',
                        'message' => 'source_document_id pada respons MBKM tidak cocok dengan permintaan.',
                    ];
                }

                return [
                    'success' => true,
                    'definitive' => false,
                    'data' => $data,
                ];
            }

            // Respons 404 atau 422: Kegagalan definitif dari MBKM (dokumen ditolak/hash mismatch/approval palsu)
            if (in_array($response->status(), [404, 422], true)) {
                $msg = $response->json('message') ?? 'Persetujuan ditolak atau tidak ditemukan di MBKM.';
                return [
                    'success' => false,
                    'definitive' => true,
                    'code' => 'ERR_APPROVAL_INVALID',
                    'message' => $msg,
                ];
            }

            // Respons 401 atau 403: Autentikasi service token bermasalah
            if (in_array($response->status(), [401, 403], true)) {
                Log::critical('SECURITY INCIDENT: Infor-Arsip MBKM service token rejected', [
                    'status' => $response->status(),
                    'attempt_id' => $attempt->id,
                ]);

                return [
                    'success' => false,
                    'definitive' => true,
                    'code' => 'ERR_MBKM_AUTH_FAILED',
                    'message' => 'Autentikasi antar-layanan ke MBKM ditolak (HTTP ' . $response->status() . ').',
                ];
            }

            // Respons 5xx: Kesalahan server internal sementara (transient)
            return [
                'success' => false,
                'definitive' => false,
                'code' => 'ERR_DEPENDENCY_UNAVAILABLE',
                'message' => 'Server MBKM mengalami gangguan sementara (HTTP ' . $response->status() . ').',
            ];
        } catch (RequestException $e) {
            $response = $e->response;
            if ($response && in_array($response->status(), [404, 422], true)) {
                return [
                    'success' => false,
                    'definitive' => true,
                    'code' => 'ERR_APPROVAL_INVALID',
                    'message' => $response->json('message') ?? 'Persetujuan ditolak atau tidak ditemukan di MBKM.',
                ];
            }

            return [
                'success' => false,
                'definitive' => false,
                'code' => 'ERR_DEPENDENCY_UNAVAILABLE',
                'message' => 'Koneksi ke server MBKM mengalami kendala HTTP: ' . $e->getMessage(),
            ];
        } catch (ConnectionException $e) {
            // Timeout atau koneksi terputus: Transient error, BUKAN kegagalan definitif
            Log::warning('MbkmVerificationService: Connection timeout while verifying approval', [
                'attempt_id' => $attempt->id,
                'approval_ref' => $attempt->approval_ref,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'definitive' => false,
                'code' => 'ERR_DEPENDENCY_UNAVAILABLE',
                'message' => 'Koneksi ke server MBKM terputus atau timeout: ' . $e->getMessage(),
            ];
        } catch (Throwable $e) {
            Log::error('MbkmVerificationService Exception: ' . $e->getMessage(), [
                'attempt_id' => $attempt->id,
                'approval_ref' => $attempt->approval_ref,
            ]);

            return [
                'success' => false,
                'definitive' => false,
                'code' => 'ERR_SYSTEM_FAILURE',
                'message' => 'Terjadi kesalahan sistem saat menghubungi MBKM: ' . $e->getMessage(),
            ];
        }
    }
}
