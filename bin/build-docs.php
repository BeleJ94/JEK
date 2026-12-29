<?php
/**
 * Régénère les PDF de docs/ à partir de leurs sources HTML (docs/src/*.html) avec Edge ou Chrome sans fenêtre.
 *   php bin/build-docs.php            tous les documents
 *   php bin/build-docs.php guide      seulement les sources dont le nom commence par « guide »
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$map = [
    'guide-utilisateur' => 'J-HESABU-Guide-utilisateur.pdf',
    'presentation' => 'J-HESABU-Presentation.pdf',
    'cahier-de-tests' => 'J-HESABU-Cahier-de-tests.pdf',
    'verification-demandes' => 'J-HESABU-Verification-des-demandes.pdf',
];
$filter = $argv[1] ?? '';

$candidates = [
    getenv('BROWSER') ?: '',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    '/usr/bin/chromium', '/usr/bin/google-chrome',
];
$browser = null;
foreach ($candidates as $c) {
    if ($c !== '' && is_file($c)) { $browser = $c; break; }
}
if ($browser === null) {
    fwrite(STDERR, "Navigateur introuvable : définissez BROWSER=chemin/vers/msedge.exe\n");
    exit(1);
}

foreach ($map as $src => $pdf) {
    if ($filter !== '' && !str_starts_with($src, $filter)) {
        continue;
    }
    $in = realpath("$root/docs/src/$src.html");
    $out = "$root/docs/$pdf";
    $url = 'file:///' . str_replace('\\', '/', ltrim($in, '/'));
    $cmd = sprintf('"%s" --headless --disable-gpu --no-pdf-header-footer --virtual-time-budget=5000 --print-to-pdf=%s %s',
        $browser, escapeshellarg($out), escapeshellarg($url));
    exec($cmd . ' 2>&1', $lines, $code);
    if ($code !== 0 || !is_file($out)) {
        fwrite(STDERR, "Échec pour $src\n" . implode("\n", $lines) . "\n");
        exit(1);
    }
    echo "$pdf (" . round(filesize($out) / 1024) . " Ko)\n";
}
