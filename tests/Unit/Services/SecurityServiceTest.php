<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\LoginAttempt;
use App\Models\SecurityAlert;
use App\Models\Shop;
use App\Models\User;
use App\Models\UserSession;
use App\Services\SecurityService;
use Tests\TestCase;

final class SecurityServiceTest extends TestCase
{
    private SecurityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(SecurityService::class);
    }

    // ── validatePasswordStrength() ───────────────────────────────────────────

    public function test_password_too_short_is_invalid(): void
    {
        $result = $this->service->validatePasswordStrength('Ab1!');

        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['errors']);
    }

    public function test_password_missing_uppercase_is_invalid(): void
    {
        $result = $this->service->validatePasswordStrength('abcdefg1!');

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('majuscule', implode(' ', $result['errors']));
    }

    public function test_password_missing_special_character_is_invalid(): void
    {
        $result = $this->service->validatePasswordStrength('Abcdefg1');

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('spécial', implode(' ', $result['errors']));
    }

    public function test_strong_password_is_valid_with_high_strength_score(): void
    {
        $result = $this->service->validatePasswordStrength('Str0ng!Pass');

        $this->assertTrue($result['valid']);
        $this->assertEmpty($result['errors']);
        $this->assertSame(100, $result['strength']);
    }

    // ── canAttemptLogin() ────────────────────────────────────────────────────

    public function test_can_attempt_login_allowed_by_default(): void
    {
        $result = $this->service->canAttemptLogin('nobody@example.com');

        $this->assertTrue($result['allowed']);
    }

    public function test_can_attempt_login_blocked_after_too_many_failed_attempts(): void
    {
        $email = 'victim@example.com';
        for ($i = 0; $i < SecurityService::MAX_LOGIN_ATTEMPTS; $i++) {
            LoginAttempt::recordAttempt($email, false);
        }

        $result = $this->service->canAttemptLogin($email);

        $this->assertFalse($result['allowed']);
        $this->assertSame('too_many_attempts', $result['reason']);
    }

    public function test_can_attempt_login_blocked_when_account_locked(): void
    {
        $user = User::factory()->create([
            'email'        => 'locked@example.com',
            'locked_until' => now()->addMinutes(10),
        ]);

        $result = $this->service->canAttemptLogin($user->email);

        $this->assertFalse($result['allowed']);
        $this->assertSame('account_locked', $result['reason']);
    }

    public function test_can_attempt_login_allowed_after_lock_expires(): void
    {
        $user = User::factory()->create([
            'email'        => 'expired-lock@example.com',
            'locked_until' => now()->subMinute(),
        ]);

        $result = $this->service->canAttemptLogin($user->email);

        $this->assertTrue($result['allowed']);
    }

    // ── recordFailedLogin() ──────────────────────────────────────────────────

    public function test_record_failed_login_increments_counter(): void
    {
        $user = User::factory()->create(['failed_login_attempts' => 0]);

        $this->service->recordFailedLogin($user->email);

        $this->assertSame(1, $user->fresh()->failed_login_attempts);
        $this->assertNull($user->fresh()->locked_until);
    }

    public function test_record_failed_login_locks_account_after_max_attempts(): void
    {
        $user = User::factory()->create(['failed_login_attempts' => SecurityService::MAX_LOGIN_ATTEMPTS - 1]);

        $this->service->recordFailedLogin($user->email);

        $fresh = $user->fresh();
        $this->assertSame(SecurityService::MAX_LOGIN_ATTEMPTS, $fresh->failed_login_attempts);
        $this->assertNotNull($fresh->locked_until);
        // locked_until n'est pas casté en datetime sur le modèle User (reste une
        // chaîne) — la comparaison fonctionne quand même lexicographiquement.
        $this->assertTrue(\Illuminate\Support\Carbon::parse($fresh->locked_until)->isFuture());

        $this->assertSame(1, SecurityAlert::where('user_id', $user->id)->count());
    }

    public function test_record_failed_login_for_unknown_email_does_not_error(): void
    {
        $this->service->recordFailedLogin('ghost@example.com');

        $this->assertSame(1, LoginAttempt::where('email', 'ghost@example.com')->count());
    }

    // ── recordSuccessfulLogin() ──────────────────────────────────────────────

    public function test_record_successful_login_resets_failed_attempts(): void
    {
        $shop = Shop::create(['name' => 'Test', 'code' => 'TST', 'is_active' => true]);
        $user = User::factory()->create([
            'shop_id'                => $shop->id,
            'failed_login_attempts'  => 3,
            'locked_until'           => now()->addMinutes(5),
        ]);

        $this->actingAs($user);
        $this->service->recordSuccessfulLogin($user);

        $fresh = $user->fresh();
        $this->assertSame(0, $fresh->failed_login_attempts);
        $this->assertNull($fresh->locked_until);
        $this->assertNotNull($fresh->last_login_at);
        $this->assertSame(1, UserSession::where('user_id', $user->id)->count());
    }

    // ── unlockAccount() ──────────────────────────────────────────────────────

    public function test_unlock_account_resets_lock_state(): void
    {
        $user = User::factory()->create([
            'locked_until'           => now()->addMinutes(10),
            'failed_login_attempts'  => 5,
        ]);

        $this->service->unlockAccount($user);

        $fresh = $user->fresh();
        $this->assertNull($fresh->locked_until);
        $this->assertSame(0, $fresh->failed_login_attempts);
    }

    // ── getSecurityStats() ───────────────────────────────────────────────────

    public function test_security_stats_counts_failed_logins_today(): void
    {
        LoginAttempt::recordAttempt('a@example.com', false);
        LoginAttempt::recordAttempt('b@example.com', true);

        $stats = $this->service->getSecurityStats();

        $this->assertSame(1, $stats['failed_logins_today']);
    }
}
