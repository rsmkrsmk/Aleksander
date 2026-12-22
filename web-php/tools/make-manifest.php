<?php
/* Tworzy web-php/manifest.json: lista plików ui/ i engine/ z sumami jak w gicie (blob SHA-1).
   Plan B dla aktualizacji z GitHuba, gdy API GitHuba odmawia (limit zapytań).
   Uruchom przed każdym commitem:  php web-php/tools/make-manifest.php */
declare(strict_types=1);
$root = dirname(__DIR__);
require $root . '/engine/config.php';
$src = file_get_contents($root . '/engine/Updater.php');
preg_match("#const VERSION = '([^']+)'#", $src, $m);
$files = [];
foreach (['ui', 'engine'] as $top) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $top, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = $top . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($root . '/' . $top) + 1));
        $d = file_get_contents($f->getPathname());
        $files[$rel] = sha1('blob ' . strlen($d) . "\0" . $d);
    }
}
ksort($files);
file_put_contents($root . '/manifest.json', json_encode(['version' => $m[1] ?? '?', 'generated' => date('c'), 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'manifest.json: ' . count($files) . ' plików, wersja ' . ($m[1] ?? '?') . "\n";
