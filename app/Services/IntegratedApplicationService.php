<?php

namespace App\Services;

use App\Models\IntegratedApplication;
use DomainException;

class IntegratedApplicationService
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Provision or update the MBKM application credentials.
     */
    public function provisionMbkm(string $rawApiKey, string $rawWebhookSecret, ?string $webhookUrl = null): IntegratedApplication
    {
        if (trim($rawApiKey) === '') {
            throw new DomainException('API Key MBKM tidak boleh kosong.');
        }

        $app = IntegratedApplication::where('code', 'mbkm')->first();

        if (!$app) {
            $app = new IntegratedApplication([
                'code' => 'mbkm',
                'name' => 'Sistem Informasi MBKM Fakultas',
                'is_active' => true,
            ]);
        }

        $app->setApiKey($rawApiKey);
        $app->setWebhookSecret($rawWebhookSecret);
        if ($webhookUrl) {
            $app->webhook_url = $webhookUrl;
        }
        $app->is_active = true;
        $app->revoked_at = null;
        $app->save();

        $this->auditService->log(
            eventType: 'application.mbkm_provisioned',
            actorType: 'system',
            context: ['app_code' => 'mbkm', 'webhook_url' => $webhookUrl]
        );

        return $app;
    }

    /**
     * Rotate the MBKM API Key.
     */
    public function rotateMbkmApiKey(string $newRawApiKey): IntegratedApplication
    {
        $app = IntegratedApplication::where('code', 'mbkm')->firstOrFail();

        $app->setApiKey($newRawApiKey);
        $app->save();

        $this->auditService->log(
            eventType: 'application.mbkm_api_key_rotated',
            actorType: 'admin',
            context: ['app_code' => 'mbkm']
        );

        return $app;
    }

    /**
     * Rotate the MBKM Webhook Secret.
     */
    public function rotateMbkmWebhookSecret(string $newSecret): IntegratedApplication
    {
        $app = IntegratedApplication::where('code', 'mbkm')->firstOrFail();

        $app->setWebhookSecret($newSecret);
        $app->save();

        $this->auditService->log(
            eventType: 'application.mbkm_webhook_secret_rotated',
            actorType: 'admin',
            context: ['app_code' => 'mbkm']
        );

        return $app;
    }

    /**
     * Revoke MBKM credentials immediately.
     */
    public function revokeMbkm(): void
    {
        $app = IntegratedApplication::where('code', 'mbkm')->first();
        if ($app) {
            $app->update([
                'is_active' => false,
                'revoked_at' => now(),
            ]);

            $this->auditService->log(
                eventType: 'application.mbkm_revoked',
                actorType: 'admin',
                context: ['app_code' => 'mbkm']
            );
        }
    }

    /**
     * Authenticate an inbound service request by raw API Key.
     */
    public function authenticate(string $rawApiKey): ?IntegratedApplication
    {
        if (trim($rawApiKey) === '') {
            return null;
        }

        $hash = hash('sha256', $rawApiKey);
        $app = IntegratedApplication::where('credential_hash', $hash)
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->first();

        if ($app) {
            $app->update(['last_used_at' => now()]);
        }

        return $app;
    }
}
