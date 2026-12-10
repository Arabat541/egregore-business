<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\File;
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
}
