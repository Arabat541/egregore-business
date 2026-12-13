<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\LoginAttempt;
use App\Models\SecurityAlert;
use App\Models\User;
use App\Models\UserSession;
use App\Services\SecurityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SecurityScreenTest extends TestCase
{
    private User $admin;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true, 'name' => 'Chef Admin']);
        $this->admin->assignRole('admin');
        $this->employee = User::factory()->create(['is_active' => true, 'email' => 'bob@example.com', 'remember_token' => 'ancien-jeton']);
    }

    private function realSession(string $id, User $user): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => '1.2.3.4', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
        UserSession::create(['user_id' => $user->id, 'session_id' => $id, 'ip_address' => '1.2.3.4', 'last_activity_at' => now()]);
    }

    /** Le texte des alertes (colonne description) s'affiche. */
    public function test_alert_text_is_displayed(): void
    {
        SecurityAlert::create_alert(SecurityAlert::TYPE_BRUTE_FORCE, SecurityAlert::SEVERITY_HIGH, 'Texte de l alerte visible');

        $this->actingAs($this->admin)->get(route('admin.security.index'))->assertOk()->assertSee('Texte de l alerte visible');
        $this->actingAs($this->admin)->get(route('admin.security.alerts'))->assertOk()->assertSee('Texte de l alerte visible');
    }

    /** L'export des alertes fonctionne, suit les filtres de l'écran et indique qui a résolu. */
    public function test_alerts_export_works_and_follows_filters(): void
    {
        $brute = SecurityAlert::create_alert(SecurityAlert::TYPE_BRUTE_FORCE, SecurityAlert::SEVERITY_HIGH, 'Alerte force brute');
        SecurityAlert::create_alert(SecurityAlert::TYPE_SUSPICIOUS_LOGIN, SecurityAlert::SEVERITY_MEDIUM, 'Alerte connexion');
        $brute->resolve($this->admin->id, 'vu');

        $csv = $this->actingAs($this->admin)->get(route('admin.security.export-alerts', ['type' => 'brute_force', 'status' => 'resolved']))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('Alerte force brute', $csv);
        $this->assertStringContainsString('Chef Admin', $csv);
        $this->assertStringNotContainsString('Alerte connexion', $csv);

        $this->actingAs($this->admin)->get(route('admin.security.alerts', ['status' => 'resolved']))->assertSee('par Chef Admin');
    }

    /** L'export de l'historique suit les filtres statut / e-mail / IP de l'écran. */
    public function test_login_history_export_follows_filters(): void
    {
        LoginAttempt::recordAttempt('bob@example.com', false, null, 'invalid_password');
        LoginAttempt::recordAttempt('bob@example.com', true);
        LoginAttempt::recordAttempt('alice@example.com', false, null, 'invalid_password');

        $csv = $this->actingAs($this->admin)->get(route('admin.security.export-login-history', ['status' => 'failed', 'email' => 'bob']))
            ->assertOk()->streamedContent();
        $this->assertSame(2, substr_count(trim($csv), "\n") + 1); // en-tête + 1 ligne
        $this->assertStringContainsString('bob@example.com', $csv);
        $this->assertStringNotContainsString('alice@example.com', $csv);
    }

    /** Terminer une session supprime la VRAIE session ; toutes les sessions = aussi le cookie « se souvenir de moi ». */
    public function test_terminating_sessions_really_logs_out(): void
    {
        $this->realSession('sess-a', $this->employee);
        $this->realSession('sess-b', $this->employee);

        $one = UserSession::where('session_id', 'sess-a')->firstOrFail();
        $this->actingAs($this->admin)->delete(route('admin.security.terminate-session', $one))->assertSessionHas('success');
        $this->assertFalse(DB::table('sessions')->where('id', 'sess-a')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'sess-b')->exists());

        $this->actingAs($this->admin)->post(route('admin.security.terminate-user-sessions', $this->employee))->assertSessionHas('success');
        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->employee->id)->count());
        $this->assertNotSame('ancien-jeton', $this->employee->fresh()->remember_token);
    }

    /** « Débloquer » permet de se reconnecter tout de suite, malgré les échecs récents. */
    public function test_unlock_allows_login_immediately(): void
    {
        $service = app(SecurityService::class);
        for ($i = 0; $i < SecurityService::MAX_LOGIN_ATTEMPTS; $i++) {
            $service->recordFailedLogin('bob@example.com');
        }
        $this->assertFalse($service->canAttemptLogin('bob@example.com')['allowed']);

        $this->actingAs($this->admin)->post(route('admin.security.unlock-account', $this->employee))->assertSessionHas('success');

        $this->assertTrue($service->canAttemptLogin('bob@example.com')['allowed']);
    }

    /** Verrou expiré : le compteur repart de zéro, une seule faute ne reverrouille pas. */
    public function test_expired_lock_resets_the_counter(): void
    {
        $this->employee->update(['failed_login_attempts' => 5, 'locked_until' => now()->subMinute()]);

        app(SecurityService::class)->recordFailedLogin('bob@example.com');

        $fresh = $this->employee->fresh();
        $this->assertSame(1, (int) $fresh->failed_login_attempts);
        $this->assertFalse($fresh->locked_until !== null && $fresh->locked_until->isFuture());
    }

    /** Connexion depuis une nouvelle IP : alerte ; plus de limite automatique de sessions. */
    public function test_new_ip_alert_fires_and_no_automatic_session_limit(): void
    {
        $this->employee->update(['last_login_ip' => '9.9.9.9']);
        foreach (['s1', 's2', 's3', 's4'] as $id) {
            UserSession::create(['user_id' => $this->employee->id, 'session_id' => $id, 'ip_address' => '1.2.3.4', 'last_activity_at' => now()]);
        }

        app(SecurityService::class)->recordSuccessfulLogin($this->employee->fresh());

        $this->assertTrue(SecurityAlert::where('description', 'like', '%nouvelle adresse IP%')->exists());
        $this->assertFalse(SecurityAlert::where('type', SecurityAlert::TYPE_MULTIPLE_SESSIONS)->exists());
        $this->assertSame(5, UserSession::where('user_id', $this->employee->id)->count());
    }

    /** « Exiger un nouveau mot de passe » a un bouton ; le doublon « déconnecter de force » est retiré. */
    public function test_password_change_button_and_duplicate_route_removed(): void
    {
        $this->realSession('sess-c', $this->employee);

        $this->actingAs($this->admin)->get(route('admin.security.sessions'))
            ->assertOk()->assertSee(route('admin.security.force-password-change', $this->employee));
        $this->assertFalse(Route::has('admin.security.force-logout'));
    }
}
