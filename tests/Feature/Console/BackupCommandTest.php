<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class BackupCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/egregore_backup_test_' . uniqid();
        File::makeDirectory("{$this->dir}/local", 0755, true);
        // Vraie base SQLite sur disque, pour que la sauvegarde ait quelque chose à copier.
        File::put("{$this->dir}/app.sqlite", 'SQLite format 3');
        // La connexion de test reste ouverte en mémoire ; seule la commande lit ce
        // chemin pour savoir quel fichier sauvegarder / restaurer.
        config([
            'database.connections.' . config('database.default') . '.database' => "{$this->dir}/app.sqlite",
            'maintenance.backup.path' => "{$this->dir}/local",
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_each_backup_is_copied_to_the_second_folder(): void
    {
        config(['maintenance.backup.copy_to' => "{$this->dir}/usb"]);

        $this->artisan('app:backup', ['--type' => 'database'])->assertExitCode(0);

        $local = collect(File::files("{$this->dir}/local"))->map->getFilename()->all();
        $this->assertCount(1, $local);
        $this->assertFileExists("{$this->dir}/usb/{$local[0]}");
    }

    public function test_rotation_keeps_backups_by_age_not_by_count(): void
    {
        config(['maintenance.backup.keep_days' => 14]);
        $local = "{$this->dir}/local";

        // Une sauvegarde de nuit d'il y a 3 jours, puis 10 sauvegardes faites à la main aujourd'hui.
        File::put("{$local}/backup_full_nuit.zip", 'x');
        touch("{$local}/backup_full_nuit.zip", now()->subDays(3)->getTimestamp());
        for ($i = 1; $i <= 10; $i++) {
            File::put("{$local}/database_clic_{$i}.sql", 'x');
        }
        // Une vieille sauvegarde, au-delà des 14 jours.
        File::put("{$local}/database_vieille.sql", 'x');
        touch("{$local}/database_vieille.sql", now()->subDays(20)->getTimestamp());

        $this->artisan('app:backup', ['--type' => 'database'])->assertExitCode(0);

        $this->assertFileExists("{$local}/backup_full_nuit.zip");    // les clics ne l'effacent plus
        $this->assertFileExists("{$local}/database_clic_1.sql");
        $this->assertFileDoesNotExist("{$local}/database_vieille.sql"); // trop vieille
    }

    public function test_rotation_never_deletes_the_most_recent_backup(): void
    {
        config(['maintenance.backup.keep_days' => 14]);
        File::delete("{$this->dir}/app.sqlite"); // la sauvegarde du jour échoue…
        $old = "{$this->dir}/local/database_seule.sql";
        File::put($old, 'x');
        touch($old, now()->subDays(60)->getTimestamp());

        // Rien à sauvegarder : la commande le signale (code 1), la rotation a quand même tourné.
        $this->artisan('app:backup', ['--type' => 'files'])->assertExitCode(1);

        $this->assertFileExists($old); // …la dernière copie existante reste là
    }

    public function test_backup_fails_visibly_when_the_copy_cannot_be_made(): void
    {
        File::put("{$this->dir}/not-a-folder", 'x'); // un fichier à la place du dossier
        config(['maintenance.backup.copy_to' => "{$this->dir}/not-a-folder"]);

        $this->artisan('app:backup', ['--type' => 'database'])->assertExitCode(1);
    }

    public function test_backup_fails_when_the_database_could_not_be_saved(): void
    {
        File::delete("{$this->dir}/app.sqlite"); // base introuvable : aucune copie possible

        $this->artisan('app:backup', ['--type' => 'database'])->assertExitCode(1);
    }

    public function test_restore_makes_a_safety_backup_of_the_current_database_first(): void
    {
        File::put("{$this->dir}/local/database_2026-01-01_02-00-00.sqlite", 'ANCIENNE BASE');
        File::put("{$this->dir}/app.sqlite", 'BASE ACTUELLE');

        $this->artisan('app:backup:list', ['--restore' => '1'])
            ->expectsConfirmation('Restaurer « database_2026-01-01_02-00-00.sqlite » (du ' . date('d/m/Y H:i', filemtime("{$this->dir}/local/database_2026-01-01_02-00-00.sqlite")) . ') ?', 'yes')
            ->assertExitCode(0);

        $this->assertSame('ANCIENNE BASE', File::get("{$this->dir}/app.sqlite"));
        // La base d'avant la restauration a été sauvegardée (compressée).
        $safety = collect(File::files("{$this->dir}/local"))
            ->first(fn($f) => $f->getFilename() !== 'database_2026-01-01_02-00-00.sqlite');
        $this->assertNotNull($safety);
        $this->assertSame('BASE ACTUELLE', gzdecode(File::get($safety->getRealPath())));
    }

    // ==================== Copie hors serveur : Backblaze B2 ====================

    private function configureB2(): void
    {
        config([
            'maintenance.backup.b2.key_id'          => 'key-id',
            'maintenance.backup.b2.application_key' => 'secret',
            'maintenance.backup.include_uploads'    => false, // archive full = la base seule
        ]);
    }

    /** Réponses B2 : autorisation (clé limitée à un bucket), adresse d'envoi, puis $uploads dans l'ordre. */
    /** Réponse réelle de b2_authorize_account v3 pour une clé limitée à un bucket (bucketId null sinon). */
    private function fakeB2(array $uploads, ?string $bucketId = 'bucket-1'): void
    {
        $sequence = Http::sequence();
        foreach ($uploads as $status) {
            $sequence->push($status === 200 ? ['fileId' => 'f1'] : ['code' => 'service_unavailable'], $status);
        }

        Http::fake([
            'api.backblazeb2.com/b2api/v3/b2_authorize_account' => Http::response([
                'authorizationToken' => 'account-token',
                'apiInfo' => ['storageApi' => [
                    'apiUrl'       => 'https://api005.backblazeb2.com',
                    'bucketId'     => $bucketId,
                    'bucketName'   => $bucketId ? 'Egregore' : null,
                    'capabilities' => ['writeFiles'],
                ]],
            ]),
            'api005.backblazeb2.com/b2api/v3/b2_get_upload_url' => Http::response([
                'uploadUrl'          => 'https://pod-000.backblaze.com/b2api/v3/b2_upload_file/bucket-1/x',
                'authorizationToken' => 'upload-token',
            ]),
            'pod-000.backblaze.com/*' => $sequence,
        ]);
    }

    private function admin(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        return $admin;
    }

    public function test_backup_is_sent_to_b2_with_its_sha1(): void
    {
        $this->configureB2();
        $this->fakeB2([200]);

        $this->artisan('app:backup', ['--type' => 'database'])->assertExitCode(0);

        $archive = collect(File::files("{$this->dir}/local"))->first(fn($f) => str_starts_with($f->getFilename(), 'database_'));
        $this->assertNotNull($archive, 'La sauvegarde de la base existe');
        Http::assertSent(fn(Request $r) => str_contains($r->url(), 'b2_upload_file')
            && $r->header('X-Bz-File-Name')[0] === $archive->getFilename()
            && $r->header('X-Bz-Content-Sha1')[0] === sha1_file($archive->getRealPath())
            && $r->header('Authorization')[0] === 'upload-token');
        Http::assertSentCount(3);
    }

    public function test_full_backup_sends_the_archive_not_the_deleted_parts(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped("Extension zip absente (présente sur le serveur).");
        }
        $this->configureB2();
        $this->fakeB2([200]);

        $this->artisan("app:backup", ["--type" => "full"])->assertExitCode(0);

        Http::assertSent(fn(Request $r) => str_contains($r->url(), "b2_upload_file")
            && str_starts_with($r->header("X-Bz-File-Name")[0], "backup_full_"));
    }

    public function test_b2_upload_is_retried_once_with_a_new_upload_url(): void
    {
        $this->configureB2();
        $this->fakeB2([503, 200]);

        $this->artisan('app:backup', ['--type' => 'database'])->assertExitCode(0);

        $this->assertCount(2, Http::recorded(fn(Request $r) => str_contains($r->url(), 'b2_get_upload_url')));
    }

    public function test_b2_failure_fails_the_backup_and_notifies_admins(): void
    {
        $admin = $this->admin();
        $this->configureB2();
        $this->fakeB2([500, 500]);

        $this->artisan('app:backup', ['--type' => 'database'])->assertExitCode(1);

        $this->assertTrue(Notification::where('user_id', $admin->id)->where('title', 'Sauvegarde hors serveur échouée')->where('is_important', true)->exists());
    }

    public function test_key_not_limited_to_one_bucket_gives_a_clear_error(): void
    {
        $this->configureB2();
        $this->fakeB2([200], bucketId: null);

        $this->artisan('app:backup', ['--type' => 'database'])
            ->expectsOutputToContain('limitée à un seul bucket')
            ->assertExitCode(1);
    }

    public function test_local_only_and_unconfigured_never_call_b2(): void
    {
        Http::fake();

        $this->artisan('app:backup', ['--type' => 'database'])->assertExitCode(0); // B2 non configuré

        $this->configureB2();
        $this->artisan('app:backup', ['--type' => 'database', '--local-only' => true])->assertExitCode(0);

        Http::assertNothingSent();
    }

    public function test_backup_failure_notifies_admins(): void
    {
        $admin = $this->admin();
        File::delete("{$this->dir}/app.sqlite");

        $this->artisan('app:backup', ['--type' => 'database'])->assertExitCode(1);

        $this->assertTrue(Notification::where('user_id', $admin->id)->where('title', 'Sauvegarde échouée')->exists());
    }
}
