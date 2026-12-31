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
    'api.php' => ['cam-feed-dismiss', 'Wersja 5.12.0+ (kanał na żywo, karmienia z kamery)'],
    'Updater.php' => ['const VERSION', 'Aktualizacja z GitHuba (5.10.0+)'],
    'ReportMailer.php' => ['przerwana przez serwer', 'Próby wysyłki liczone przed startem (5.11.0+)'],
    'Report.php' => ['function context', 'Szybkie raporty (5.11.0+)'],
    'ReportPdf.php' => ['seriesIndex', 'Spis raportów w jednym przebiegu (5.11.0+)'],
    'cron-raporty.php' => ['ReportMailer::tick', 'Skrypt crona (5.7.0+)'],
    'Insights.php' => ['WFA_BOYS', 'Spostrzeżenia: zmiany tygodnia, centyl, ml/kg (5.8.0+)'],
    'CsvRepository.php' => ['appendMany', 'Zapis kilku wierszy naraz, kopie dzienne (5.11.0+)'],
    'Repository.php' => ['appendMany', 'Interfejs zapisu (5.11.0+)'],
    'MysqlRepository.php' => ['appendMany', 'Interfejs zapisu (5.11.0+)'],
    'SleepStats.php' => ['feedSuggestions', 'Porównanie z własnymi nocami, karmienia (5.12.0+)'],
    'SleepAnalysis.php' => ['NightCore', 'Trzy stany nocy (5.12.0+)'],
    'NightCore.php' => ['class NightCore', 'Reguły nocy: położenie, sen, czuwanie (5.12.0+)'],
    'Live.php' => ['class Live', 'Łóżeczko na żywo i alarm (5.12.0+)'],
    'config.php' => ['SLEEP_AUTO_MARK', 'Ustawienia 5.11.0+'],
    'Domain.php' => ['sleepSessions', 'Jedne sesje snu dla całej strony (5.11.0+)'],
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
