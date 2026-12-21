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

$root = dirname(__DIR__);
$config = require $root . '/app/bootstrap.php';
$db = $config['db'];

$options = ['keep' => '30', 'dir' => \App\Core\Backup::directory()];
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

try {
    $target = \App\Core\Backup::run($db, $dir);
} catch (\RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$removed = 0;
foreach (glob($dir . '/*.sql.gz') ?: [] as $file) {
    if ($file !== $target && filemtime($file) < time() - $keepDays * 86400) {
        unlink($file);
        $removed++;
    }
}
printf("Sauvegarde écrite : %s (%s Ko). %d ancienne(s) supprimée(s), conservation %d jours.\n", $target, number_format(filesize($target) / 1024, 0, ',', ' '), $removed, $keepDays);
