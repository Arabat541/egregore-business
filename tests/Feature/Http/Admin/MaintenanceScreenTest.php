<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Admin;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class MaintenanceScreenTest extends TestCase
{
    private User $admin;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['shop_id' => null, 'is_active' => true, 'name' => 'Chef Admin']);
        $this->admin->assignRole('admin');
        $this->dir = sys_get_temp_dir() . '/egregore_maint_test_' . uniqid();
        File::makeDirectory($this->dir, 0755, true);
        File::put("{$this->dir}/database_2026-01-01_02-00-00.sql.gz", str_repeat('x', 2048));
        config(['maintenance.backup.path' => $this->dir, 'maintenance.schedule.cleanup_day' => 'sunday']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** Page : jour en français, place réellement utilisée (pas le disque du serveur), rappel de copie, bon menu pour la confirmation. */
    public function test_page_shows_real_usage_french_day_and_reminder(): void
    {
        $this->actingAs($this->admin)->get(route('admin.maintenance.index'))
            ->assertOk()
            ->assertSee('Chaque dimanche à')
            ->assertDontSee('Sunday')
            ->assertSee('Place utilisée par l\'application', false)
            ->assertSee('2 Ko')
            ->assertDontSee('Espace libre')
            ->assertSee('Téléchargez-en une régulièrement')
            ->assertSee('#cleanupForm select[name="type"]', false);
    }

    /** Échec : seule la raison utile est affichée, pas la sortie complète de la commande. */
    public function test_backup_failure_shows_a_short_message(): void
    {
        config(['database.connections.' . config('database.default') . '.database' => "{$this->dir}/absent.sqlite"]);

        $response = $this->actingAs($this->admin)->post(route('admin.maintenance.backup'), ['type' => 'database']);

        $error = session('error');
        $this->assertStringContainsString('Fichier SQLite non trouvé', $error);
        $this->assertStringNotContainsString('╔', $error);
        $this->assertStringNotContainsString('SAUVEGARDE - EGREGORE', $error);
    }

    /** « Fichiers uniquement » sans fichier à sauvegarder : pas de faux succès. */
    public function test_files_backup_with_nothing_to_save_is_not_a_success(): void
    {
        config(['maintenance.backup.include_uploads' => false]);

        $this->actingAs($this->admin)->post(route('admin.maintenance.backup'), ['type' => 'files'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Aucun fichier'));
        $this->assertFalse(ActivityLog::where('action', 'system_backup')->exists());
    }

    /** Une opération lancée à la main garde le nom de l'admin ; celle de la nuit est « Automatique ». */
    public function test_recent_operations_show_who_launched_them(): void
    {
        $this->actingAs($this->admin)->post(route('admin.maintenance.cleanup'), ['type' => 'sessions'])->assertSessionHas('success');
        $this->assertSame($this->admin->id, ActivityLog::where('action', 'system_cleanup')->value('user_id'));

        $this->artisan('app:cleanup', ['--force' => true, '--type' => 'sessions'])->assertExitCode(0);

        $this->actingAs($this->admin)->get(route('admin.maintenance.index'))
            ->assertSee('Chef Admin')->assertSee('Automatique');
    }
}
