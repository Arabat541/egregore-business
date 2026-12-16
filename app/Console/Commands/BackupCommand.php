<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;
use Carbon\Carbon;
use App\Models\ActivityLog;
use App\Models\Notification;
use App\Services\NotificationService;
use App\Support\B2Uploader;
use App\Support\MysqlClient;
use ZipArchive;

/**
 * Commande de sauvegarde de la base de données et des fichiers
 */
class BackupCommand extends Command
{
    protected $signature = 'app:backup 
                            {--type=full : Type de sauvegarde (full, database, files)}
                            {--keep= : Nombre de jours de sauvegardes à conserver}
                            {--no-compress : Ne pas compresser la sauvegarde}
                            {--local-only : Ne pas recopier vers BACKUP_COPY_PATH (sauvegarde de sécurité avant restauration)}
                            {--by= : Identifiant de l\'admin qui a lancé la sauvegarde}';

    protected $description = 'Sauvegarde la base de données et les fichiers uploadés';

    private string $backupPath;
    private string $timestamp;
    private string $offServerError = '';

    public function handle(): int
    {
        $this->info('');
        $this->info('╔══════════════════════════════════════════════════════════════╗');
        $this->info('║           SAUVEGARDE - EGREGORE BUSINESS                     ║');
        $this->info('╚══════════════════════════════════════════════════════════════╝');
        $this->info('');

        $this->timestamp = Carbon::now()->format('Y-m-d_H-i-s');
        $this->backupPath = config('maintenance.backup.path', storage_path('backups'));

        // Créer le dossier de sauvegarde s'il n'existe pas
        if (!File::exists($this->backupPath)) {
            File::makeDirectory($this->backupPath, 0755, true);
            $this->info("📁 Dossier de sauvegarde créé : {$this->backupPath}");
        }

        $type = $this->option('type');
        $startTime = microtime(true);
        $backupFiles = [];

        try {
            if (in_array($type, ['full', 'database'])) {
                $dbBackup = $this->backupDatabase();
                if (!$dbBackup) {
                    // Sans base sauvegardée, la commande DOIT échouer : sinon la sauvegarde
                    // planifiée et la sauvegarde de sécurité d'une restauration semblent
                    // réussies alors qu'il n'existe aucune copie.
                    return $this->failVisibly('Sauvegarde échouée', 'La base de données n\'a pas pu être sauvegardée.');
                }
                $backupFiles['database'] = $dbBackup;
            }

            if (in_array($type, ['full', 'files'])) {
                $filesBackup = $this->backupFiles();
                if ($filesBackup) {
                    $backupFiles['files'] = $filesBackup;
                }

            }

            // Compresser si plusieurs fichiers ou si demandé
            $archive = null;
            if ($type === 'full' && !$this->option('no-compress') && count($backupFiles) > 0) {
                $archive = $this->createFullBackupArchive($backupFiles);
            }
            // Ce qui existe vraiment sur le disque : l'archive a remplacé les fichiers séparés.
            $produced = $archive ? [$archive] : array_values(array_filter($backupFiles));

            // Rotation des anciennes sauvegardes
            $this->rotateBackups($this->backupPath);

            if ($backupFiles === []) {
                // Rien n'a été créé (« fichiers uniquement » sans fichier) : pas de faux succès.
                return $this->failVisibly('Sauvegarde échouée', 'Aucun fichier à sauvegarder (aucun fichier envoyé, ou sauvegarde des fichiers désactivée).');
            }

            // Logger la sauvegarde
            $this->logBackup($backupFiles);

            $copied = $this->option('local-only') || $this->copyOffServer();
            $sent   = $this->option('local-only') || $this->sendToB2($produced);

            // Pas de « Sauvegarde terminée avec succès » si la copie hors serveur a échoué.
            if (!$copied || !$sent) {
                return $this->failVisibly('Sauvegarde hors serveur échouée', $this->offServerError);
            }

            $this->displaySummary($startTime, $backupFiles);

            return 0;

        } catch (\Throwable $e) {
            Log::error('Backup failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return $this->failVisibly('Sauvegarde échouée', $e->getMessage());
        }
    }

    /**
     * Sauvegarde la base de données
     */
    private function backupDatabase(): ?string
    {
        $this->info('💾 Sauvegarde de la base de données...');

        $connection = config('database.default');
        $driver = config("database.connections.{$connection}.driver");

        if ($driver === 'mysql') {
            return $this->backupMySQL();
        } elseif ($driver === 'sqlite') {
            return $this->backupSQLite();
        } else {
            $this->warn("   ⚠️ Driver {$driver} non supporté pour la sauvegarde automatique");
            return null;
        }
    }

    /**
     * Sauvegarde MySQL (mysqldump lancé par proc_open : exec() est désactivé chez Hostinger)
     */
    private function backupMySQL(): ?string
    {
        $compress = config('maintenance.backup.compress', true) && !$this->option('no-compress');
        $filename = "database_{$this->timestamp}.sql" . ($compress ? '.gz' : '');
        $filepath = "{$this->backupPath}/{$filename}";

        try {
            MysqlClient::dump($filepath);
        } catch (\Throwable $e) {
            $this->error('   ❌ ' . $e->getMessage());
            return null;
        }

        $size = $this->formatBytes(filesize($filepath));
        $this->info("   ✓ Base de données sauvegardée : {$filename} ({$size})");

        return $filepath;
    }
    /**
     * Sauvegarde SQLite
     */
    private function backupSQLite(): ?string
    {
        $connection = config('database.default');
        $database = config("database.connections.{$connection}.database");

        if (!File::exists($database)) {
            $this->error("   ❌ Fichier SQLite non trouvé : {$database}");
            return null;
        }

        $filename = "database_{$this->timestamp}.sqlite";
        $filepath = "{$this->backupPath}/{$filename}";

        // Copier le fichier SQLite
        File::copy($database, $filepath);

        // Compresser
        if (config('maintenance.backup.compress', true) && !$this->option('no-compress')) {
            $gzFilepath = $filepath . '.gz';
            $this->compressFile($filepath, $gzFilepath);
            unlink($filepath);
            $filepath = $gzFilepath;
            $filename .= '.gz';
        }

        $size = $this->formatBytes(filesize($filepath));
        $this->info("   ✓ Base de données sauvegardée : {$filename} ({$size})");

        return $filepath;
    }

    /**
     * Sauvegarde les fichiers uploadés
     */
    private function backupFiles(): ?string
    {
        if (!config('maintenance.backup.include_uploads', true)) {
            $this->info('📂 Sauvegarde des fichiers désactivée');
            return null;
        }

        $this->info('📂 Sauvegarde des fichiers uploadés...');

        $sourcePath = storage_path('app/public');
        
        if (!File::exists($sourcePath) || count(File::allFiles($sourcePath)) === 0) {
            $this->info('   ℹ️ Aucun fichier à sauvegarder');
            return null;
        }

        $filename = "files_{$this->timestamp}.zip";
        $filepath = "{$this->backupPath}/{$filename}";

        $zip = new ZipArchive();
        if ($zip->open($filepath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->error('   ❌ Impossible de créer l\'archive ZIP');
            return null;
        }

        $files = File::allFiles($sourcePath);
        $count = 0;

        foreach ($files as $file) {
            $relativePath = str_replace($sourcePath . '/', '', $file->getRealPath());
            $zip->addFile($file->getRealPath(), $relativePath);
            $count++;
        }

        $zip->close();

        $size = $this->formatBytes(filesize($filepath));
        $this->info("   ✓ {$count} fichiers sauvegardés : {$filename} ({$size})");

        return $filepath;
    }

    /**
     * Crée une archive complète
     */
    private function createFullBackupArchive(array $backupFiles): ?string
    {
        $this->info('📦 Création de l\'archive complète...');

        $filename = "backup_full_{$this->timestamp}.zip";
        $filepath = "{$this->backupPath}/{$filename}";

        $zip = new ZipArchive();
        if ($zip->open($filepath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->error('   ❌ Impossible de créer l\'archive ZIP complète');
            return null;
        }

        foreach ($backupFiles as $type => $file) {
            if ($file && File::exists($file)) {
                $zip->addFile($file, basename($file));
            }
        }

        // Ajouter un fichier d'info
        $info = [
            'created_at' => Carbon::now()->toIso8601String(),
            'app_name' => config('app.name'),
            'app_env' => config('app.env'),
            'laravel_version' => app()->version(),
            'php_version' => PHP_VERSION,
            'files' => array_map('basename', array_filter($backupFiles)),
        ];
        $zip->addFromString('backup_info.json', json_encode($info, JSON_PRETTY_PRINT));

        $zip->close();

        // Supprimer les fichiers individuels
        foreach ($backupFiles as $file) {
            if ($file && File::exists($file)) {
                unlink($file);
            }
        }

        $size = $this->formatBytes(filesize($filepath));
        $this->info("   ✓ Archive complète créée : {$filename} ({$size})");

        return $filepath;
    }

    /**
     * Rotation des anciennes sauvegardes
     */
    /**
     * Recopie les sauvegardes dans le second dossier (BACKUP_COPY_PATH), puis y
     * applique la même rotation. Faux si la copie a échoué : la commande sort alors
     * en erreur pour que l'échec se voie dans les journaux.
     */
    private function copyOffServer(): bool
    {
        $target = (string) config('maintenance.backup.copy_to', '');
        if ($target === '') {
            if (B2Uploader::isConfigured()) {
                return true; // la copie hors serveur passe par Backblaze B2
            }
            $this->warn('⚠️  Aucune copie hors du serveur : renseignez BACKUP_COPY_PATH (autre disque, clé USB, dossier synchronisé).');
            return true;
        }

        try {
            if (!File::exists($target)) {
                File::makeDirectory($target, 0755, true);
            }

            foreach (File::files($this->backupPath) as $file) {
                $name = $file->getFilename();
                if (preg_match('/^(backup_full_|database_|files_)/', $name) && !File::exists("{$target}/{$name}")) {
                    File::copy($file->getRealPath(), "{$target}/{$name}");
                }
            }

            $this->rotateBackups($target);
            $this->info("📤 Sauvegardes recopiées dans : {$target}");

            return true;
        } catch (\Throwable $e) {
            $this->offServerError = "Copie vers {$target} impossible : " . $e->getMessage();
            $this->error("❌ Copie vers {$target} impossible : " . $e->getMessage());
            Log::error('Backup copy failed', ['target' => $target, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function rotateBackups(string $path): void
    {
        $this->info('🔄 Rotation des anciennes sauvegardes...');

        // Par âge et non par nombre : sinon quelques sauvegardes faites à la main
        // (bouton « Sauvegarder ») suffisaient à effacer toutes celles de la nuit.
        $keepDays = (int) ($this->option('keep') ?? config('maintenance.backup.keep_days', 14));
        $limit    = now()->subDays($keepDays)->getTimestamp();

        $backups = collect(File::files($path))
            ->filter(fn ($file) => preg_match('/^(backup_full_|database_|files_)/', $file->getFilename()))
            ->sortByDesc(fn ($file) => $file->getMTime())
            ->values();

        // La plus récente reste toujours, même vieille : si les sauvegardes s'arrêtent,
        // on ne veut pas finir sans aucune copie.
        $toDelete = $backups->slice(1)->filter(fn ($file) => $file->getMTime() < $limit);
        $deletedCount = 0;

        foreach ($toDelete as $file) {
            unlink($file->getRealPath());
            $deletedCount++;
        }

        if ($deletedCount > 0) {
            $this->info("   ✓ {$deletedCount} ancienne(s) sauvegarde(s) supprimée(s)");
        } else {
            $this->info("   ℹ️ Aucune sauvegarde à supprimer");
        }
    }

    /**
     * Compresse un fichier avec gzip
     */
    private function compressFile(string $source, string $destination): void
    {
        $data = file_get_contents($source);
        $gzdata = gzencode($data, 9);
        file_put_contents($destination, $gzdata);
    }

    /**
     * Formate la taille en bytes
     */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $unitIndex = 0;

        while ($bytes >= 1024 && $unitIndex < count($units) - 1) {
            $bytes /= 1024;
            $unitIndex++;
        }

        return round($bytes, 2) . ' ' . $units[$unitIndex];
    }

    /**
     * Envoie les fichiers de cette sauvegarde dans le bucket Backblaze B2.
     * Faux si un envoi échoue (le message est gardé pour la notification).
     *
     * @param list<string> $files
     */
    private function sendToB2(array $files): bool
    {
        if (!B2Uploader::isConfigured()) {
            return true;
        }

        try {
            foreach ($files as $file) {
                B2Uploader::upload($file);
                $this->info('☁️  Envoyé vers Backblaze B2 : ' . basename($file));
            }

            return true;
        } catch (\Throwable $e) {
            $this->offServerError = $e->getMessage();
            $this->error('❌ ' . $e->getMessage());
            Log::error('Backup B2 upload failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Échec visible : message à l'écran, notification aux admins, code 1.
     * Avant, un échec n'allait que dans un journal que personne ne lit.
     */
    private function failVisibly(string $title, string $message): int
    {
        $this->error("❌ {$title} : {$message}");

        try {
            app(NotificationService::class)->notifyRole(
                'admin',
                Notification::TYPE_SYSTEM,
                $title,
                $message,
                route('admin.maintenance.index')
            )->each->update(['is_important' => true, 'color' => 'danger', 'icon' => 'bi-cloud-slash']);
        } catch (\Throwable $e) {
            Log::error('Backup failure notification failed', ['error' => $e->getMessage()]);
        }

        return 1;
    }

    /**
     * Logger la sauvegarde
     */
    private function logBackup(array $backupFiles): void
    {
        ActivityLog::create([
            'user_id' => $this->option('by') ?: null,
            'action' => 'system_backup',
            'description' => 'Sauvegarde système effectuée',
            'new_values' => [
                'files' => array_map('basename', array_filter($backupFiles)),
                'path' => $this->backupPath,
            ],
            'ip_address' => '127.0.0.1',
        ]);

        Log::info('System backup completed', ['files' => $backupFiles]);
    }

    /**
     * Affiche le résumé
     */
    private function displaySummary(float $startTime, array $backupFiles): void
    {
        $duration = round(microtime(true) - $startTime, 2);

        $this->info('');
        $this->info('══════════════════════════════════════════════════════════════');
        $this->info('                         RÉSUMÉ                               ');
        $this->info('══════════════════════════════════════════════════════════════');
        $this->info("Emplacement : {$this->backupPath}");
        $this->info("Durée : {$duration} secondes");
        $this->info('');
        $this->info('✅ Sauvegarde terminée avec succès !');
    }
}
