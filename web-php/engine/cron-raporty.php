<?php
/* ============================================================================
   CRON: cykliczna wysyłka raportów PDF e-mailem (od 5.7.0)

   cPanel → Zadania Cron → „Raz na godzinę” (0 * * * *), polecenie:
     /usr/local/bin/php /home/phpmapy1/panel-engine/cron-raporty.php >/dev/null 2>&1

   Ręcznie (SSH / terminal cPanel):
     php panel-engine/cron-raporty.php           sprawdź i wyślij należne raporty
     php panel-engine/cron-raporty.php status    pokaż ustawienia, plan i ostatnie wysyłki
     php panel-engine/cron-raporty.php test      wyślij próbny raport z poprzedniego tygodnia

   Ustawienia: panel-data/raporty-mail.cfg (opis: web-php/README.md rozdział 16).
   ============================================================================ */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Tylko z wiersza polecen (cron).\n"); }

// katalog danych: układ hostingu (panel-engine obok panel-data) albo repozytorium (engine obok data)
if (!defined('PANEL_DATA_DIR') && getenv('PANEL_DATA_DIR')) define('PANEL_DATA_DIR', rtrim((string)getenv('PANEL_DATA_DIR'), '/'));
if (!defined('PANEL_DATA_DIR')) {
    $hosting = dirname(__DIR__) . '/panel-data';
    define('PANEL_DATA_DIR', is_dir($hosting) ? $hosting : dirname(__DIR__) . '/data');
}
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/ReportMailer.php';

$now = new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get()));
$repo = make_repository();
$cmd = $argv[1] ?? 'run';

if ($cmd === 'status') {
    echo json_encode(ReportMailer::status($now), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}
if ($cmd === 'test') {
    $r = ReportMailer::test($repo, $now);
    echo ($r['ok'] ? 'OK: ' : 'BŁĄD: ') . $r['msg'], "\n";
    exit($r['ok'] ? 0 : 1);
}
$done = ReportMailer::tick($repo, $now, true);
if ($done) echo implode("\n", $done), "\n";
exit(0);
