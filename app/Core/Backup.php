<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Sauvegarde de la base avec mysqldump, compressée : storage/backups/<base>-<date>-<heure>[-suffixe].sql.gz.
 * Utilisée par bin/backup.php et avant chaque réinitialisation des données. mysqldump est cherché dans MYSQLDUMP_PATH
 * (.env), puis dans XAMPP, puis dans le PATH. Le mot de passe passe par un fichier d'options temporaire, jamais par la
 * ligne de commande.
 */
final class Backup
{
    public static function directory(): string
    {
        return dirname(__DIR__, 2) . '/storage/backups';
    }

    /** Écrit la sauvegarde et renvoie son chemin ; lève une RuntimeException en cas d'échec. */
    public static function run(array $db, ?string $dir = null, string $suffix = ''): string
    {
        $dir = rtrim($dir ?? self::directory(), '/\\');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Dossier de sauvegarde inaccessible : $dir");
        }
        $binary = (string) Env::get('MYSQLDUMP_PATH', '');
        if ($binary === '') {
            $binary = 'mysqldump';
            foreach (['C:/xampp/mysql/bin/mysqldump.exe', '/opt/lampp/bin/mysqldump'] as $candidate) {
                if (is_file($candidate)) {
                    $binary = $candidate;
                }
            }
        }
        $credentials = (string) tempnam(sys_get_temp_dir(), 'bac');
        file_put_contents($credentials, sprintf(
            "[client]\nhost=%s\nport=%d\nuser=%s\npassword=\"%s\"\n",
            $db['host'], $db['port'], $db['user'], addcslashes((string) $db['pass'], "\\\"")
        ));
        @chmod($credentials, 0600);

        $target = sprintf('%s/%s-%s%s.sql.gz', $dir, preg_replace('/[^A-Za-z0-9_]/', '_', (string) $db['name']), date('Ymd-His'), $suffix !== '' ? '-' . $suffix : '');
        $command = sprintf(
            '%s --defaults-extra-file=%s --single-transaction --routines --default-character-set=utf8mb4 %s',
            escapeshellarg($binary), escapeshellarg($credentials), escapeshellarg((string) $db['name'])
        );
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            unlink($credentials);
            throw new \RuntimeException("Impossible de lancer mysqldump ($binary).");
        }
        $out = gzopen($target . '.part', 'wb9');
        $bytes = 0;
        while (!feof($pipes[1])) {
            $chunk = fread($pipes[1], 1 << 16);
            if ($chunk !== false && $chunk !== '') {
                $bytes += strlen($chunk);
                gzwrite($out, $chunk);
            }
        }
        gzclose($out);
        $errors = trim((string) stream_get_contents($pipes[2]));
        $code = proc_close($process);
        unlink($credentials);
        // Une sauvegarde vide ou interrompue ne doit jamais passer pour bonne.
        if ($code !== 0 || $bytes < 1000) {
            @unlink($target . '.part');
            throw new \RuntimeException("Échec de la sauvegarde (code $code). $errors");
        }
        rename($target . '.part', $target);

        return $target;
    }
}
