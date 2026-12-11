<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Sauvegarde / restauration MySQL par mysqldump et mysql.
 *
 * Lancés par proc_open (composant Process), sans shell : chez Hostinger, exec(),
 * shell_exec() et system() sont désactivés dans PHP, proc_open ne l'est pas.
 * Le mot de passe passe par un fichier temporaire (0600), jamais sur la ligne de
 * commande visible des autres utilisateurs du serveur.
 */
final class MysqlClient
{
    /** Écrit la base courante dans $path, compressée si le nom finit par .gz. */
    public static function dump(string $path): void
    {
        $gz  = str_ends_with($path, '.gz');
        $out = $gz ? gzopen($path, 'wb6') : fopen($path, 'wb');
        if (!$out) {
            throw new RuntimeException("Impossible d'écrire {$path}");
        }

        try {
            // Écrit au fil de l'eau : la base n'est jamais chargée en mémoire.
            self::run(
                (string) (config('maintenance.backup.mysqldump_path') ?: 'mysqldump'),
                ['--single-transaction', '--quick', '--no-tablespaces', self::connection()['database']],
                fn(string $chunk) => $gz ? gzwrite($out, $chunk) : fwrite($out, $chunk),
            );
        } catch (\Throwable $e) {
            $gz ? gzclose($out) : fclose($out);
            @unlink($path);
            throw new RuntimeException('Sauvegarde MySQL impossible : ' . $e->getMessage(), 0, $e);
        }
        $gz ? gzclose($out) : fclose($out);
    }

    /** Recharge un fichier .sql dans la base courante. */
    public static function import(string $sqlPath): void
    {
        $in = fopen($sqlPath, 'rb');
        if (!$in) {
            throw new RuntimeException("Impossible de lire {$sqlPath}");
        }

        try {
            self::run((string) (config('maintenance.backup.mysql_path') ?: 'mysql'), [self::connection()['database']], null, $in);
        } finally {
            fclose($in);
        }
    }

    /**
     * @param  list<string>  $args
     * @param  (callable(string): mixed)|null  $output  reçoit la sortie standard morceau par morceau
     * @param  resource|null  $input
     */
    private static function run(string $binary, array $args, ?callable $output, $input = null): void
    {
        $db  = self::connection();
        $cnf = tempnam(sys_get_temp_dir(), 'mysql_');
        file_put_contents($cnf, sprintf(
            "[client]\nhost=\"%s\"\nport=\"%s\"\nuser=\"%s\"\npassword=\"%s\"\n",
            ...array_map(fn($v) => addcslashes((string) $v, "\"\\"), [$db['host'], $db['port'], $db['username'], $db['password']])
        ));
        chmod($cnf, 0600);

        try {
            // --defaults-extra-file doit être la première option.
            $process = new Process([$binary, "--defaults-extra-file={$cnf}", ...$args]);
            $process->setTimeout(null);
            if ($input !== null) {
                $process->setInput($input);
            }
            $errors = '';
            $process->run(function (string $type, string $buffer) use ($output, &$errors): void {
                if ($type === Process::ERR) {
                    $errors .= $buffer;
                } elseif ($output) {
                    $output($buffer);
                }
            });

            if (!$process->isSuccessful()) {
                throw new RuntimeException(trim($errors ?: $process->getErrorOutput()) ?: "{$binary} a échoué (code {$process->getExitCode()})");
            }
        } finally {
            @unlink($cnf);
        }
    }

    /** @return array{host:string,port:string,username:string,password:string,database:string} */
    private static function connection(): array
    {
        $c = config('database.connections.' . config('database.default'));

        return [
            'host'     => (string) ($c['host'] ?? '127.0.0.1'),
            'port'     => (string) ($c['port'] ?? '3306'),
            'username' => (string) ($c['username'] ?? ''),
            'password' => (string) ($c['password'] ?? ''),
            'database' => (string) ($c['database'] ?? ''),
        ];
    }
}
