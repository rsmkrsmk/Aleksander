<?php
/* ============================================================================
   DIAGNOSTYKA SILNIKA (5.7.2) — jednorazowy skrypt do public_html/.
   Pokazuje, który plik api.php naprawdę czyta strona, czy jest aktualny,
   i czyści pamięć skompilowanych plików PHP (OPcache).
   Otwórz: https://phpmapy1.webd.pro/diag-silnik.php
   PO UŻYCIU USUŃ TEN PLIK z public_html.
   ============================================================================ */
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
require __DIR__ . '/paths.php';
$eng = PANEL_ENGINE_DIR;
echo "Silnik (PANEL_ENGINE_DIR): $eng\n";
echo "Dane   (PANEL_DATA_DIR):   " . PANEL_DATA_DIR . "\n";
echo "PHP: " . PHP_VERSION . ' (' . PHP_SAPI . ")\n\n";

$need = [
    'api.php' => ['update-check', 'Wersja 5.10.0+ (aktualizacja z GitHuba)'],
    'Updater.php' => ['const VERSION', 'Aktualizacja z GitHuba (5.10.0+)'],
    'ReportMailer.php' => ['sendPackage', 'Pakiet e-mail (5.7.1+)'],
    'Report.php' => ['seriesAnchors', 'Raporty dla zakresu dat (5.6.1+)'],
    'ReportPdf.php' => ['hero(', 'Wygląd „Leśna bajka” (5.6.2+)'],
    'cron-raporty.php' => ['ReportMailer::tick', 'Skrypt crona (5.7.0+)'],
    'Insights.php' => ['WFA_BOYS', 'Spostrzeżenia: zmiany tygodnia, centyl, ml/kg (5.8.0+)'],
    'CsvRepository.php' => ['csvTail', 'Przyrostowe pobieranie dla urządzenia (5.9.0+)'],
    'Domain.php' => ['public static function birthDate', 'Domain zgodny z 5.8.0'],
];
$bad = 0;
foreach ($need as $f => [$needle, $what]) {
    $p = $eng . '/' . $f;
    if (!is_file($p)) { echo "BRAK      $f  ← nie ma tego pliku w $eng\n"; $bad++; continue; }
    $src = (string)file_get_contents($p);
    $ok = str_contains($src, $needle);
    if (!$ok) $bad++;
    printf("%-9s %-18s %7d B  zmieniony %s  %s\n", $ok ? 'OK' : 'STARY', $f, strlen($src), date('Y-m-d H:i', filemtime($p)), $ok ? $what : '← stara wersja pliku (brak: ' . $what . ')');
}
foreach (['lib/tfpdf/tfpdf.php', 'lib/tfpdf/font/unifont/gelasio-italic.ttf', 'lib/tfpdf/font/unifont/gelasio-bolditalic.ttf', 'lib/tfpdf/font/unifont/manrope-400.ttf', 'lib/tfpdf/font/unifont/manrope-700.ttf'] as $f) {
    $p = $eng . '/' . $f;
    if (!is_file($p)) { echo "BRAK      $f\n"; $bad++; }
}
// kopie api.php w złych miejscach (częsta pomyłka przy wgrywaniu)
foreach ([__DIR__ . '/api.php', __DIR__ . '/engine/api.php', dirname(__DIR__) . '/api.php'] as $p) {
    if (is_file($p)) echo "UWAGA     dodatkowy api.php w: $p (nie jest używany — nowy plik ma być w $eng)\n";
}

echo "\nOPcache (pamięć skompilowanych plików PHP):\n";
if (function_exists('opcache_get_status') && ($st = @opcache_get_status(false)) && !empty($st['opcache_enabled'])) {
    $ini = ini_get_all('opcache', false);
    echo '  włączony; sprawdzanie zmian plików: ' . (!empty($ini['opcache.validate_timestamps']) ? 'tak, co ' . (int)$ini['opcache.revalidate_freq'] . ' s' : 'NIE (stare wersje zostają do wyczyszczenia)') . "\n";
    $n = 0;
    foreach (glob($eng . '/*.php') ?: [] as $p) if (@opcache_invalidate($p, true)) $n++;
    $reset = @opcache_reset();
    echo "  wyczyszczono: $n plików silnika" . ($reset ? ' + cała pamięć (opcache_reset)' : '') . "\n";
} else {
    echo "  wyłączony albo niedostępny dla skryptów\n";
}

echo "\n" . ($bad ? "WYNIK: $bad problem(y) powyżej — wgraj brakujące/stare pliki do $eng\n"
                  : "WYNIK: pliki silnika są aktualne. Odśwież stronę i sprawdź /api/report-mail\n");
echo "\nPo sprawdzeniu USUŃ diag-silnik.php z public_html.\n";
