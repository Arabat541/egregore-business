<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Support\MysqlClient;
use Tests\TestCase;

final class MysqlClientTest extends TestCase
{
    /**
     * Chez Hostinger, ces fonctions sont désactivées (disable_functions) : un appel
     * fait planter la page (« Call to undefined function »). proc_open reste permis.
     */
    public function test_app_never_calls_functions_disabled_on_hostinger(): void
    {
        $disabled = ['exec', 'shell_exec', 'system', 'passthru', 'popen', 'symlink', 'link'];
        $calls = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ));
            foreach ($tokens as $i => $t) {
                $isName = is_array($t) && in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true);
                if (!$isName || !in_array(strtolower(ltrim($t[1], '\\')), $disabled, true) || ($tokens[$i + 1] ?? null) !== '(') {
                    continue;
                }
                $prev = $tokens[$i - 1] ?? null;
                if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                    continue; // méthode ($x->exec(), Foo::system()) ou déclaration
                }
                $calls[] = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname()) . ':' . $t[2] . ' ' . $t[1] . '()';
            }
        }

        $this->assertSame([], $calls, 'Fonctions désactivées chez Hostinger appelées dans app/');
    }

    /** Aller-retour réel sur MySQL (base jetable), si un serveur MySQL local répond. */
    public function test_dump_then_import_restores_the_data_on_real_mysql(): void
    {
        $bin = getenv('MYSQL_TEST_BIN') ?: 'C:\\laragon\\bin\\mysql\\mysql-8.4.3-winx64\\bin';
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        try {
            $pdo = new \PDO('mysql:host=127.0.0.1;port=3306', 'root', '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 2]);
        } catch (\Throwable) {
            $this->markTestSkipped('Pas de serveur MySQL local (127.0.0.1, root).');
        }
        if (!is_file("{$bin}/mysqldump{$ext}")) {
            $this->markTestSkipped("mysqldump introuvable dans {$bin} (variable MYSQL_TEST_BIN).");
        }

        $db = 'egregore_backup_test';
        $pdo->exec("DROP DATABASE IF EXISTS `{$db}`");
        $pdo->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4");
        $pdo->exec("CREATE TABLE `{$db}`.`clients` (id INT PRIMARY KEY, nom VARCHAR(100))");
        $pdo->exec("INSERT INTO `{$db}`.`clients` VALUES (1, 'Kouamé \"K\" l''Ivoirien'), (2, 'Awa')");

        $previous = config('database.default');
        config([
            'database.connections.backup_test' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306',
                'username' => 'root', 'password' => '', 'database' => $db,
            ],
            'database.default' => 'backup_test',
            'maintenance.backup.mysqldump_path' => "{$bin}/mysqldump{$ext}",
            'maintenance.backup.mysql_path' => "{$bin}/mysql{$ext}",
        ]);
        $gz  = sys_get_temp_dir() . '/egregore_dump_' . uniqid() . '.sql.gz';
        $sql = substr($gz, 0, -3);

        try {
            MysqlClient::dump($gz);
            $this->assertStringContainsString('CREATE TABLE `clients`', (string) gzdecode((string) file_get_contents($gz)));

            $pdo->exec("DROP TABLE `{$db}`.`clients`");
            file_put_contents($sql, gzdecode((string) file_get_contents($gz)));
            MysqlClient::import($sql);

            $rows = $pdo->query("SELECT nom FROM `{$db}`.`clients` ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
            $this->assertSame(['Kouamé "K" l\'Ivoirien', 'Awa'], $rows);
        } finally {
            config(['database.default' => $previous]);
            @unlink($gz);
            @unlink($sql);
            $pdo->exec("DROP DATABASE IF EXISTS `{$db}`");
        }
    }

    public function test_dump_fails_cleanly_and_leaves_no_partial_file(): void
    {
        $previous = config('database.default');
        config([
            'database.connections.backup_test' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306',
                'username' => 'root', 'password' => '', 'database' => 'egregore_inexistante',
            ],
            'database.default' => 'backup_test',
            'maintenance.backup.mysqldump_path' => base_path('programme-introuvable'),
        ]);
        $path = sys_get_temp_dir() . '/egregore_dump_' . uniqid() . '.sql.gz';

        try {
            MysqlClient::dump($path);
            $this->fail('La sauvegarde aurait dû échouer.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('Sauvegarde MySQL impossible', $e->getMessage());
        } finally {
            config(['database.default' => $previous]);
        }
        $this->assertFileDoesNotExist($path);
    }
}
