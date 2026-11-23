<?php

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AdminService
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Check if the single admin has already been provisioned.
     */
    public function hasAdmin(): bool
    {
        return User::count() > 0;
    }

    /**
     * Get the single operational admin.
     */
    public function getAdmin(): ?User
    {
        return User::first();
    }

    /**
     * Provision the one and only administrator.
     */
    public function provisionAdmin(string $name, string $email, string $password): User
    {
        if ($this->hasAdmin()) {
            throw new DomainException('Sistem Infor-Arsip hanya mengizinkan tepat satu akun Admin internal. Akun sudah ada.');
        }

        if (strlen($password) < 8) {
            throw new DomainException('Password Admin minimal 8 karakter.');
        }

        $user = User::create([
            'name' => trim($name),
            'email' => strtolower(trim($email)),
            'password' => $password, // will be hashed by cast 'password' => 'hashed'
            'is_active' => true,
        ]);

        $this->auditService->log(
            eventType: 'admin.provisioned',
            actorType: 'system',
            actorId: $user->id,
            context: ['admin_email' => $user->email, 'admin_name' => $user->name]
        );

        return $user;
    }

    /**
     * Attempt login with rate-limiting and audit log.
     */
    public function attemptLogin(string $email, string $password, string $ip = '127.0.0.1', string $userAgent = 'Browser'): bool
    {
        $throttleKey = 'admin-login:' . strtolower(trim($email)) . '|' . $ip;

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $this->auditService->logSecurityEvent(
                category: 'brute_force',
                severity: \App\Enums\SecuritySeverity::HIGH,
                actionTaken: 'login_throttled',
                sourceFingerprint: "ip:{$ip}|email:{$email}"
            );
            throw ValidationException::withMessages([
                'email' => ["Terlalu banyak percobaan login. Silakan coba lagi dalam {$seconds} detik."],
            ]);
        }

        $user = User::where('email', strtolower(trim($email)))->first();

        if (!$user || !Hash::check($password, $user->password) || !$user->is_active) {
            RateLimiter::hit($throttleKey, 300); // lock increment

            $this->auditService->log(
                eventType: 'admin.login_failed',
                actorType: 'anonymous',
                actorId: null,
                context: ['attempted_email' => $email, 'ip' => $ip]
            );

            return false;
        }

        RateLimiter::clear($throttleKey);

        $user->update(['last_login_at' => now()]);
        Auth::login($user);

        $this->auditService->log(
            eventType: 'admin.login_successful',
            actorType: 'admin',
            actorId: $user->id,
            context: ['admin_email' => $user->email, 'ip' => $ip, 'user_agent' => $userAgent]
        );

        return true;
    }

    /**
     * Logout admin.
     */
    public function logout(): void
    {
        $user = Auth::user();
        if ($user) {
            $this->auditService->log(
                eventType: 'admin.logout',
                actorType: 'admin',
                actorId: $user->id,
                context: ['admin_email' => $user->email]
            );
        }

        Auth::logout();
    }
}
