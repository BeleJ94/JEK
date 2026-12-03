<?php

declare(strict_types=1);

/**
 * Sauvegarde de la base : php bin/backup.php [--keep=30] [--dir=chemin]
 *
 * Écrit storage/backups/<base>-<date>-<heure>.sql.gz avec mysqldump, puis supprime les sauvegardes de plus de
 * --keep jours. À planifier une fois par jour (cron, Planificateur de tâches). Les photos (storage/photos) ne sont pas
 * dans la base : les copier à part.
 *
 * mysqldump est cherché dans MYSQLDUMP_PATH (.env), puis dans le PATH, puis dans XAMPP.
 */

use App\Core\Env;

$root = dirname(__DIR__);
$config = require $root . '/app/bootstrap.php';
$db = $config['db'];

$options = ['keep' => '30', 'dir' => $root . '/storage/backups'];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(keep|dir)=(.+)$/', $argument, $m)) {
        $options[$m[1]] = $m[2];
    } else {
        fwrite(STDERR, "Option inconnue : $argument\nUsage : php bin/backup.php [--keep=30] [--dir=chemin]\n");
        exit(2);
    }
}
$keepDays = max(1, (int) $options['keep']);
$dir = rtrim($options['dir'], '/\\');
if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
    fwrite(STDERR, "Dossier de sauvegarde inaccessible : $dir\n");
    exit(1);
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

// Le mot de passe passe par un fichier d'options temporaire, jamais par la ligne de commande (visible des autres processus).
$credentials = tempnam(sys_get_temp_dir(), 'bac');
file_put_contents($credentials, sprintf(
    "[client]\nhost=%s\nport=%d\nuser=%s\npassword=\"%s\"\n",
    $db['host'], $db['port'], $db['user'], addcslashes((string) $db['pass'], "\\\"")
));
@chmod($credentials, 0600);

$target = sprintf('%s/%s-%s.sql.gz', $dir, preg_replace('/[^A-Za-z0-9_]/', '_', (string) $db['name']), date('Ymd-His'));
$command = sprintf(
    '%s --defaults-extra-file=%s --single-transaction --routines --default-character-set=utf8mb4 %s',
    escapeshellarg($binary), escapeshellarg($credentials), escapeshellarg((string) $db['name'])
);

$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($process)) {
    unlink($credentials);
    fwrite(STDERR, "Impossible de lancer mysqldump ($binary).\n");
    exit(1);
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
    fwrite(STDERR, "Échec de la sauvegarde (code $code). $errors\n");
    exit(1);
}
rename($target . '.part', $target);

$removed = 0;
foreach (glob($dir . '/*.sql.gz') ?: [] as $file) {
    if ($file !== $target && filemtime($file) < time() - $keepDays * 86400) {
        unlink($file);
        $removed++;
    }
}
printf("Sauvegarde écrite : %s (%s Ko). %d ancienne(s) supprimée(s), conservation %d jours.\n", $target, number_format(filesize($target) / 1024, 0, ',', ' '), $removed, $keepDays);
