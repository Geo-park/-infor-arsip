<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\SecurityEvent;
use App\Enums\SecuritySeverity;
use Illuminate\Support\Facades\Request;

class AuditService
{
    /**
     * Record sanitized audit log.
     */
    public function log(
        string $eventType,
        string $actorType = 'system',
        ?string $actorId = null,
        ?string $documentId = null,
        ?string $issuanceAttemptId = null,
        array $context = []
    ): AuditLog {
        // Redact any potential sensitive keys
        $sanitized = $this->sanitizeContext($context);

        return AuditLog::create([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'document_id' => $documentId,
            'issuance_attempt_id' => $issuanceAttemptId,
            'event_type' => $eventType,
            'context_sanitized' => $sanitized,
            'ip_address' => Request::ip() ?? '127.0.0.1',
            'user_agent' => Request::userAgent() ?? 'CLI/System',
            'created_at' => now(),
        ]);
    }

    /**
     * Record a security incident / anomaly.
     */
    public function logSecurityEvent(
        string $category,
        SecuritySeverity $severity,
        string $actionTaken,
        ?string $applicationId = null,
        ?string $sourceFingerprint = null
    ): SecurityEvent {
        return SecurityEvent::create([
            'application_id' => $applicationId,
            'category' => $category,
            'severity' => $severity,
            'source_fingerprint' => $sourceFingerprint ?? (Request::ip() ?? 'unknown-source'),
            'action_taken' => $actionTaken,
            'created_at' => now(),
        ]);
    }

    private function sanitizeContext(array $context): array
    {
        $sensitiveKeys = [
            'password', 'password_confirmation', 'api_key', 'raw_key',
            'token', 'raw_token', 'secret', 'webhook_secret', 'credential'
        ];

        $clean = [];
        foreach ($context as $key => $val) {
            if (in_array(strtolower($key), $sensitiveKeys, true)) {
                $clean[$key] = '[REDACTED]';
            } elseif (is_array($val)) {
                $clean[$key] = $this->sanitizeContext($val);
            } else {
                $clean[$key] = $val;
            }
        }

        return $clean;
    }
}
