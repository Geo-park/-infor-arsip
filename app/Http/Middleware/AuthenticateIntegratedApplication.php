<?php

namespace App\Http\Middleware;

use App\Enums\SecuritySeverity;
use App\Models\IntegratedApplication;
use App\Services\AuditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateIntegratedApplication
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $rawApiKey = $request->bearerToken();

        if (blank($rawApiKey)) {
            $this->auditService->logSecurityEvent(
                category: 'unauthorized',
                severity: SecuritySeverity::LOW,
                actionTaken: 'Rejected request with missing Bearer API Key',
                sourceFingerprint: $request->ip()
            );

            return response()->json([
                'error' => 'ERR_UNAUTHORIZED',
                'message' => 'Bearer API Key wajib disertakan pada header Authorization.',
            ], 401);
        }

        $hash = hash('sha256', $rawApiKey);
        $app = IntegratedApplication::where('credential_hash', $hash)->first();

        if (!$app) {
            $this->auditService->logSecurityEvent(
                category: 'unauthorized',
                severity: SecuritySeverity::MEDIUM,
                actionTaken: 'Rejected request with invalid API Key credential',
                sourceFingerprint: $request->ip()
            );

            return response()->json([
                'error' => 'ERR_UNAUTHORIZED',
                'message' => 'API Key tidak valid.',
            ], 401);
        }

        if ($app->isRevoked() || !$app->is_active) {
            $this->auditService->logSecurityEvent(
                category: 'unauthorized',
                severity: SecuritySeverity::HIGH,
                actionTaken: 'Rejected request from revoked or inactive application',
                applicationId: $app->id,
                sourceFingerprint: $request->ip()
            );

            return response()->json([
                'error' => 'ERR_UNAUTHORIZED',
                'message' => 'API Key aplikasi telah dinonaktifkan atau dicabut.',
            ], 401);
        }

        // Timing-safe verification of the hash
        if (!hash_equals($app->credential_hash, $hash)) {
            return response()->json([
                'error' => 'ERR_UNAUTHORIZED',
                'message' => 'Verifikasi API Key gagal.',
            ], 401);
        }

        // Update last used timestamp
        $app->update(['last_used_at' => now()]);

        // Bind authenticated application to request attributes
        $request->attributes->set('authenticated_application', $app);

        return $next($request);
    }
}
