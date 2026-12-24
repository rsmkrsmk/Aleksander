<?php
/* ============================================================================
   CYKLICZNA WYSYŁKA RAPORTÓW PDF E-MAILEM (od 5.7.0)

   Ustawienia: panel-data/raporty-mail.cfg (tworzony sam przy pierwszym
   uruchomieniu, domyślnie WYŁĄCZONY). Adresy ustawia się TYLKO w tym pliku
   (cPanel → Menedżer plików), bo strona nie ma logowania — gdyby adresy dało
   się zmienić ze strony, każdy z linkiem mógłby przekierować raporty do siebie.

   Kiedy sprawdzane: (1) zadanie cron w cPanel co godzinę: php panel-engine/cron-raporty.php
   (2) zapasowo przy zwykłym ruchu: /api/status (strona) i /api/revision (urządzenie),
   najwyżej raz na 5 minut. Każdy termin wysyłany jest jeden raz, w ciągu 24 h od
   swojej godziny (bez dosyłania zaległości); błąd → ponowienie po 30 min, najwyżej 6 prób.

   Stan wysyłek: panel-data/raporty-mail.json (ostatnie wysyłki i dziennik 30 zdarzeń).
   ============================================================================ */
declare(strict_types=1);

final class ReportMailer
{
    const CHECK_EVERY_S = 300;      // sprawdzanie przy zwykłym ruchu: najwyżej co 5 min
    const RETRY_AFTER_S = 1800;     // po błędzie: ponowienie po 30 min
    const MAX_TRIES = 6;            // najwyżej 6 prób na jeden okres
    const TEST_EVERY_S = 600;       // „Wyślij próbnie” najwyżej raz na 10 min
    const SEND_WINDOW_S = 86400;    // 5.7.1: okres wysyłany tylko w ciągu 24 h od swojej chwili (bez dosyłania starych danych)
    const KINDS = ['dzien' => 'day', 'tydzien' => 'week', 'miesiac' => 'month', 'pakiet' => 'package'];
    const KIND_NAMES = ['dzien' => 'Raport dzienny', 'tydzien' => 'Raport tygodniowy', 'miesiac' => 'Raport miesięczny', 'pakiet' => 'Pakiet: 3 raporty i kopia danych'];

    public static function dir(): string { return dirname(Config::dataFile()); }
    public static function cfgFile(): string { return self::dir() . '/raporty-mail.cfg'; }
    public static function stateFile(): string { return self::dir() . '/raporty-mail.json'; }

    const TEMPLATE = <<<'CFG'
; ============================================================================
; Leśny Dziennik — cykliczna wysyłka raportów PDF e-mailem (od 5.7.0)
; Po zmianie zapisz plik — działa od razu. Opis: web-php/README.md rozdział 16.
; ============================================================================

; 1 = wysyłka włączona, 0 = wyłączona
wlaczone = 0

; adresy odbiorców, rozdzielone przecinkami
adresy = "pierwszy@example.com, drugi@example.com"

; które raporty wysyłać (można kilka, po przecinku):
;   tydzien = poprzedni tydzień pn–nd, dzien = wczorajszy dzień, miesiac = poprzedni miesiąc
;   pakiet  = raz w tygodniu (dzien_tygodnia, godzina) jeden list z 4 plikami: cały okres dzień po dniu,
;             cały okres tydzień po tygodniu, ostatnie 7 dni dzień po dniu i kopia bazy danych CSV
raporty = "tydzien"

; raport tygodniowy: dzień tygodnia wysyłki (1 = poniedziałek … 7 = niedziela)
dzien_tygodnia = 1
; raport miesięczny: dzień miesiąca wysyłki (1–28)
dzien_miesiaca = 1
; godzina wysyłki (0–23) — wszystkich raportów
godzina = 7

; nadawca (adres w domenie hostingu ma największą szansę nie trafić do spamu)
nadawca = "raporty@phpmapy1.webd.pro"
nazwa_nadawcy = "Leśny Dziennik"

; sposób wysyłki: mail = poczta hostingu (funkcja PHP mail, nic więcej nie trzeba)
;                 smtp = własna skrzynka (np. Gmail z hasłem aplikacji)
wysylka = "mail"
smtp_host = ""
; 465 z szyfrowaniem ssl albo 587 z szyfrowaniem tls
smtp_port = 465
smtp_szyfrowanie = "ssl"
smtp_login = ""
smtp_haslo = ""
CFG;

    /* ----------------------------- ustawienia ------------------------------ */
    public static function config(): array
    {
        $f = self::cfgFile();
        if (!is_file($f)) @file_put_contents($f, self::TEMPLATE . "\n", LOCK_EX);
        $raw = is_file($f) ? @parse_ini_file($f, false, INI_SCANNER_RAW) : false;
        if (!is_array($raw)) $raw = [];
        $s = static fn(string $k, string $def = '') => trim((string)($raw[$k] ?? $def), " \t\"'");
        $emails = [];
        foreach (preg_split('/[,;\s]+/', $s('adresy')) as $a) {
            $a = trim($a);
            if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL) && !str_ends_with(strtolower($a), '@example.com')) $emails[] = $a;
        }
        $kinds = [];
        foreach (preg_split('/[,;\s]+/', strtolower($s('raporty', 'tydzien'))) as $k) {
            $k = strtr($k, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z', 'ł' => 'l']);
            if (isset(self::KINDS[$k]) && !in_array($k, $kinds, true)) $kinds[] = $k;
        }
        return [
            'exists' => is_file($f),
            'enabled' => in_array(strtolower($s('wlaczone', '0')), ['1', 'tak', 'true', 'on', 'yes'], true),
            'emails' => $emails, 'kinds' => $kinds,
            'weekday' => max(1, min(7, (int)$s('dzien_tygodnia', '1'))),
            'monthday' => max(1, min(28, (int)$s('dzien_miesiaca', '1'))),
            'hour' => max(0, min(23, (int)$s('godzina', '7'))),
            'from' => filter_var($s('nadawca'), FILTER_VALIDATE_EMAIL) ? $s('nadawca') : 'raporty@' . preg_replace('/^www\./', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')),
            'fromName' => $s('nazwa_nadawcy', 'Leśny Dziennik') ?: 'Leśny Dziennik',
            'driver' => strtolower($s('wysylka', 'mail')) === 'smtp' ? 'smtp' : 'mail',
            'smtp' => ['host' => $s('smtp_host'), 'port' => (int)$s('smtp_port', '465') ?: 465, 'secure' => strtolower($s('smtp_szyfrowanie', 'ssl')),
                       'user' => $s('smtp_login'), 'pass' => (string)($raw['smtp_haslo'] ?? '')],
        ];
    }

    private static function loadState(): array
    {
        $j = is_file(self::stateFile()) ? json_decode((string)file_get_contents(self::stateFile()), true) : null;
        return is_array($j) ? $j + ['sent' => [], 'log' => [], 'checkedAt' => 0, 'testAt' => 0] : ['sent' => [], 'log' => [], 'checkedAt' => 0, 'testAt' => 0];
    }
    private static function saveState(array $st): void
    {
        $st['log'] = array_slice($st['log'], -30);
        $f = self::stateFile();
        @file_put_contents($f . '.tmp', json_encode($st, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        @rename($f . '.tmp', $f);
    }

    /* ---------------------------- harmonogram ------------------------------ */
    /** Ostatni należny okres danego rodzaju: [klucz okresu, data do Report::build, chwila wysyłki] albo null. */
    public static function duePeriod(string $kind, array $c, DateTimeImmutable $now): ?array
    {
        $today = $now->setTime(0, 0, 0);
        if ($kind === 'dzien') {
            $send = $today->setTime($c['hour'], 0);
            if ($now < $send) { $send = $send->modify('-1 day'); }
            $day = $send->modify('-1 day')->format('Y-m-d');
            return ['key' => $day, 'date' => $day, 'sendAt' => $send];
        }
        if ($kind === 'tydzien') {
            $mon = $today->modify('-' . ((int)$today->format('N') - 1) . ' days');
            $send = $mon->modify('+' . ($c['weekday'] - 1) . ' days')->setTime($c['hour'], 0);
            if ($now < $send) { $send = $send->modify('-7 days'); $mon = $mon->modify('-7 days'); }
            $prevMon = $mon->modify('-7 days');
            return ['key' => $prevMon->format('o-\\WW'), 'date' => $prevMon->format('Y-m-d'), 'sendAt' => $send];
        }
        if ($kind === 'pakiet') {
            // ten sam dzień i godzina co raport tygodniowy; okres = 7 dni kończące się w dniu wysyłki
            $mon = $today->modify('-' . ((int)$today->format('N') - 1) . ' days');
            $send = $mon->modify('+' . ($c['weekday'] - 1) . ' days')->setTime($c['hour'], 0);
            if ($now < $send) $send = $send->modify('-7 days');
            return ['key' => $send->format('Y-m-d'), 'date' => $send->format('Y-m-d'), 'sendAt' => $send];
        }
        if ($kind === 'miesiac') {
            $first = $today->modify('first day of this month');
            $send = $first->modify('+' . ($c['monthday'] - 1) . ' days')->setTime($c['hour'], 0);
            if ($now < $send) { $first = $first->modify('first day of previous month'); $send = $first->modify('+' . ($c['monthday'] - 1) . ' days')->setTime($c['hour'], 0); }
            $prev = $first->modify('first day of previous month');
            return ['key' => $prev->format('Y-m'), 'date' => $prev->format('Y-m-d'), 'sendAt' => $send];
        }
        return null;
    }
    /** Najbliższa przyszła wysyłka danego rodzaju (do wyświetlenia). */
    public static function nextSend(string $kind, array $c, DateTimeImmutable $now): DateTimeImmutable
    {
        $due = self::duePeriod($kind, $c, $now);
        $step = ['dzien' => '+1 day', 'tydzien' => '+7 days', 'pakiet' => '+7 days', 'miesiac' => 'first day of next month'][$kind];
        $n = $due['sendAt']->modify($step);
        if ($kind === 'miesiac') $n = $n->setTime(0, 0)->modify('+' . ($c['monthday'] - 1) . ' days')->setTime($c['hour'], 0);
        return $n;
    }

    /* ------------------------------ wysyłka -------------------------------- */
    /**
     * Sprawdza i wysyła należne raporty. $force = true pomija odstęp 5 min (cron).
     * Zwraca listę opisów wykonanych akcji (dla crona / testów).
     */
    public static function tick(Repository $repo, DateTimeImmutable $now, bool $force = false): array
    {
        $done = [];
        $c = self::config();
        if (!$c['enabled'] || !$c['emails'] || !$c['kinds']) return $done;
        $lock = @fopen(self::dir() . '/raporty-mail.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return $done;     // inna wysyłka w toku
        try {
            $st = self::loadState();
            if (!$force && $now->getTimestamp() - (int)$st['checkedAt'] < self::CHECK_EVERY_S) return $done;
            $st['checkedAt'] = $now->getTimestamp();
            self::saveState($st);
            $entries = null;
            foreach ($c['kinds'] as $kind) {
                $due = self::duePeriod($kind, $c, $now);
                if ($due === null || $now < $due['sendAt']) continue;
                if ($now->getTimestamp() - $due['sendAt']->getTimestamp() > self::SEND_WINDOW_S) continue;   // za późno: czekamy na następny termin
                $prev = $st['sent'][$kind] ?? [];
                if (($prev['key'] ?? '') === $due['key'] && (($prev['ok'] ?? false) || ($prev['skipped'] ?? false))) continue;
                $tries = ($prev['key'] ?? '') === $due['key'] ? (int)($prev['tries'] ?? 0) : 0;
                if ($tries >= self::MAX_TRIES) continue;
                if ($tries > 0 && $now->getTimestamp() - (int)($prev['at'] ?? 0) < self::RETRY_AFTER_S) continue;
                // 5.11.0: próba zapisana PRZED wysyłką — gdy serwer przerwie pracę (limit czasu, pamięci), następna jest
                // za 30 min i najwyżej 6 razy, a nie co 5 minut przez całą dobę
                $st['sent'][$kind] = ['key' => $due['key'], 'ok' => false, 'skipped' => false, 'tries' => $tries + 1, 'at' => $now->getTimestamp(),
                    'msg' => 'próba ' . ($tries + 1) . ' z ' . self::MAX_TRIES . ' przerwana przez serwer przed końcem'];
                self::saveState($st);
                $entries ??= $repo->allEntries();
                $res = $kind === 'pakiet'
                    ? self::sendPackage($entries, $due['date'], $c, $now, '', $repo->rawCsv())
                    : self::sendReport($entries, self::KINDS[$kind], $due['date'], $c, $now, '');
                $st['sent'][$kind] = ['key' => $due['key'], 'ok' => $res['ok'], 'skipped' => $res['skipped'] ?? false,
                    'tries' => $tries + 1, 'at' => $now->getTimestamp(), 'msg' => $res['msg']];
                $st['log'][] = ['at' => $now->format('Y-m-d H:i'), 'kind' => $kind, 'period' => $due['key'], 'ok' => $res['ok'] || ($res['skipped'] ?? false), 'msg' => $res['msg']];
                self::saveState($st);
                $done[] = $kind . ' ' . $due['key'] . ': ' . $res['msg'];
            }
        } finally {
            flock($lock, LOCK_UN); fclose($lock);
        }
        return $done;
    }

    /** Próbna wysyłka teraz (przycisk na stronie): pakiet (gdy ustawiony) albo raport z poprzedniego tygodnia; najwyżej raz na 10 min. */
    public static function test(Repository $repo, DateTimeImmutable $now): array
    {
        $c = self::config();
        if (!$c['emails']) return ['ok' => false, 'msg' => 'Brak adresów w pliku raporty-mail.cfg.'];
        $st = self::loadState();
        $wait = self::TEST_EVERY_S - ($now->getTimestamp() - (int)$st['testAt']);
        if ($wait > 0) return ['ok' => false, 'msg' => 'Próbną wysyłkę można powtórzyć za ' . (int)ceil($wait / 60) . ' min.'];
        $st['testAt'] = $now->getTimestamp(); self::saveState($st);
        if (in_array('pakiet', $c['kinds'], true)) {
            $date = $now->format('Y-m-d');
            $res = self::sendPackage($repo->allEntries(), $date, $c, $now, '[próba] ', $repo->rawCsv());
        } else {
            $date = $now->modify('-7 days')->format('Y-m-d');
            $res = self::sendReport($repo->allEntries(), 'week', $date, $c, $now, '[próba] ', true);
        }
        $st = self::loadState();
        $st['log'][] = ['at' => $now->format('Y-m-d H:i'), 'kind' => 'proba', 'period' => $date, 'ok' => $res['ok'], 'msg' => $res['msg']];
        self::saveState($st);
        return $res;
    }

    private static function sendReport(array $entries, string $range, string $date, array $c, DateTimeImmutable $now, string $prefix, bool $evenEmpty = false): array
    {
        require_once __DIR__ . '/Report.php';
        try {
            $d = Report::build($entries, $range, $date, $now, static fn() => SleepStats::analyses($entries, 400));
            if (!$evenEmpty && $d['totals']['entries'] === 0) return ['ok' => false, 'skipped' => true, 'msg' => 'pominięto: brak wpisów w okresie'];
            $pdf = Report::pdf($d);
            $subject = $prefix . $d['brand'] . ' · ' . $d['title'] . ' · ' . $d['subtitle'];
            [$html, $text] = self::body($d);
            $err = self::send($c, $c['emails'], $subject, $html, $text, [[Report::fileName($d), $pdf]]);
            return $err === null
                ? ['ok' => true, 'msg' => 'wysłano do ' . count($c['emails']) . ' ' . (count($c['emails']) === 1 ? 'adresu' : 'adresów') . ' (' . Report::fileName($d) . ', ' . round(strlen($pdf) / 1024) . ' KB)']
                : ['ok' => false, 'msg' => 'błąd wysyłki: ' . $err];
        } catch (Throwable $e) {
            error_log('Raport e-mail: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return ['ok' => false, 'msg' => 'błąd raportu: ' . $e->getMessage()];
        }
    }

    /**
     * 5.7.1: pakiet — jeden list z 3 plikami:
     *  1) cały okres od pierwszego wpisu, raport za raportem dzień po dniu (bardzo szczegółowy),
     *  2) cały okres, raport za raportem tydzień po tygodniu (pn–nd),
     *  3) ostatnie 7 dni (kończące się w dniu wysyłki) dzień po dniu,
     *  4) (od 5.7.2) kopia pliku danych karmienia.csv — ta sama co /export.csv (wszystkie wpisy).
     * Pliki 1 i 2 nie mają limitu długości serii (strona ma limit 200 dni / 60 tygodni tylko dla pobierania).
     */
    private static function sendPackage(array $entries, string $date, array $c, DateTimeImmutable $now, string $prefix, string $csv = ''): array
    {
        require_once __DIR__ . '/Report.php';
        try {
            $first = Report::firstDate($entries);
            if ($first === null) return ['ok' => false, 'skipped' => true, 'msg' => 'pominięto: dziennik jest pusty'];
            $memo = null;
            $nights = static function () use (&$memo, $entries) { return $memo ??= SleepStats::analyses($entries, 400); };
            $weekFrom = (new DateTimeImmutable($date . ' 12:00'))->modify('-6 days')->format('Y-m-d');
            $specs = [
                ['day', $first, $date, 'Cały okres — dzień po dniu', 'raporty-caly-okres-dzien-po-dniu'],
                ['week', $first, $date, 'Cały okres — tydzień po tygodniu', 'raporty-caly-okres-tydzien-po-tygodniu'],
                ['day', $weekFrom, $date, 'Ostatni tydzień — dzień po dniu', 'raporty-ostatni-tydzien-dzien-po-dniu'],
            ];
            $files = []; $list = []; $total = 0;
            foreach ($specs as [$range, $f, $t, $label, $base]) {
                $s = Report::series($entries, $range, $f, $t, $now, $nights, true);
                $pdf = Report::pdfSeries($s);
                $name = $base . '-' . $s['from'] . '_' . $s['to'] . '.pdf';
                $files[] = [$name, $pdf, 'application/pdf']; $total += strlen($pdf);
                $unit = $range === 'day' ? ['raport dzienny', 'raporty dzienne', 'raportów dziennych'] : ['raport tygodniowy', 'raporty tygodniowe', 'raportów tygodniowych'];
                $list[] = [$label, $s['subtitle'] . ' · ' . Report::plural($s['count'], ...$unit) . ' · ' . self::size(strlen($pdf)), $name];
            }
            // 4) kopia bazy danych (CSV) — do odtworzenia albo importu na stronie
            if ($csv !== '') {
                $csvName = 'karmienia-kopia-' . $now->format('Y-m-d-H-i') . '.csv';
                $files[] = [$csvName, $csv, 'text/csv'];
                $total += strlen($csv);
                $rows = max(0, substr_count(rtrim($csv, "\n"), "\n"));
                $list[] = ['Kopia bazy danych (karmienia.csv)', Report::plural($rows, 'wiersz', 'wiersze', 'wierszy') . ' · ' . self::size(strlen($csv)) . ' · stan z ' . $now->format('d.m.Y H:i'), $csvName];
            }
            // podsumowanie w treści listu: tydzień pn–nd z dniem wysyłki (przy wysyłce w niedzielę = ostatnie 7 dni)
            $sum = Report::build($entries, 'week', $date, $now);
            $from7 = new DateTimeImmutable($weekFrom . ' 12:00'); $to7 = new DateTimeImmutable($date . ' 12:00');
            $subject = $prefix . $sum['brand'] . ' · Raporty z tygodnia · ' . Report::fmtRange($from7, $to7);
            // 5.8.0: „Co się zmieniło” (ostatnie 7 pełnych dni vs 7 wcześniejszych) i centyl wagi
            $changes = []; $centile = null;
            try {
                require_once __DIR__ . '/Insights.php';
                $ins = Insights::all($entries, $now);
                $changes = ['title' => 'Co się zmieniło: ' . Report::fmtDatePl($ins['week']['cur']['from']) . '–' . Report::fmtDatePl($ins['week']['cur']['to'])
                    . ' wobec ' . Report::fmtDatePl($ins['week']['prev']['from']) . '–' . Report::fmtDatePl($ins['week']['prev']['to']), 'lines' => Insights::weekLines($ins['week'])];
                $cl = $ins['centile']['last'];
                if ($cl) $centile = self::pctText($cl['pct']) . ' centyl WHO (' . Report::fmtG($cl['g']) . ', ' . Report::fmtDatePl($cl['date']) . ')';
            } catch (Throwable $e) {
                error_log('Raport e-mail (spostrzeżenia): ' . $e->getMessage());
            }
            [$html, $text] = self::body($sum, 'Raporty z tygodnia', Report::fmtRange($from7, $to7), $list, $changes, $centile);
            $err = self::send($c, $c['emails'], $subject, $html, $text, $files);
            $note = $total > 20 * 1024 * 1024 ? ' — uwaga: załączniki ponad 20 MB, część skrzynek może odrzucić list' : '';
            return $err === null
                ? ['ok' => true, 'msg' => 'wysłano ' . count($files) . ' pliki do ' . count($c['emails']) . ' ' . (count($c['emails']) === 1 ? 'adresu' : 'adresów') . ' (razem ' . self::size($total) . ')' . $note]
                : ['ok' => false, 'msg' => 'błąd wysyłki: ' . $err];
        } catch (Throwable $e) {
            error_log('Raport e-mail (pakiet): ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return ['ok' => false, 'msg' => 'błąd raportu: ' . $e->getMessage()];
        }
    }
    private static function size(int $b): string
    {
        return $b >= 1048576 ? Report::fmtNum($b / 1048576, 1) . ' MB' : round($b / 1024) . ' KB';
    }

    /** Treść listu: krótkie podsumowanie (HTML w stylu strony + zwykły tekst). PDF w załączniku. */
    public static function pctText(float $p): string { return $p < 1 ? 'poniżej 1.' : ($p > 99 ? 'powyżej 99.' : (int)round($p) . '.'); }

    private static function body(array $d, ?string $title = null, ?string $subtitle = null, array $files = [], array $changes = [], ?string $centile = null): array
    {
        $t = $d['totals']; $multi = $d['range'] !== 'day';
        $sleep = $multi ? Report::fmtH((int)round($t['avg']['sleep'])) . ' h średnio na dzień' : Report::fmtMin($t['sleepDay'] + $t['sleepNight']);
        $lastW = $d['weights'] ? $d['weights'][count($d['weights']) - 1] : null;
        $rows = [
            ['Karmienia', $t['feeds'] . ($multi ? ' (śr. ' . Report::fmtNum($t['avg']['feeds'], 1) . ' na dzień)' : '')],
            ['Butelki', Report::fmtNum($t['milkMl']) . ' ml' . ($multi ? ' (śr. ' . Report::fmtNum($t['avg']['milkMl']) . ' ml na dzień)' : '')],
            ['Pieluchy', 'mokre ' . $t['wet'] . ', brudne ' . $t['dirty']],
            ['Sen', $sleep . ($t['sleepEst'] > 0 && $t['sleepDay'] + $t['sleepNight'] > 0 ? ' (w tym szacunek z karmień ' . round($t['sleepEst'] / ($t['sleepDay'] + $t['sleepNight']) * 100) . '%)' : '')],
            ['Średnia przerwa', $t['gapAvg'] !== null ? Report::fmtMin($t['gapAvg']) : '—'],
            ['Waga', $lastW ? Report::fmtG($lastW['g']) . ' (' . Report::fmtDatePl($lastW['date']) . ')' : 'brak ważenia w okresie'],
        ];
        if ($centile !== null) $rows[] = ['Centyl wagi', $centile];
        $e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $fl = '';
        foreach ($files as $i => [$label, $info, $name]) {
            $fl .= '<div style="padding:9px 12px;margin:6px 0;background:#f3e8d0;border-radius:12px"><div style="font-weight:700;font-size:14px;color:#33281c">' . ($i + 1) . '. ' . $e($label) . '</div>'
                . '<div style="font-size:12px;color:#8a7658;margin-top:2px">' . $e($info) . '</div><div style="font-size:11px;color:#b0a083;margin-top:2px">' . $e($name) . '</div></div>';
        }
        $ch = '';
        if (!empty($changes['lines'])) {
            $ch = '<div style="font-family:Georgia,serif;font-style:italic;font-weight:700;font-size:16px;margin:18px 0 2px">Co się zmieniło</div>'
                . '<div style="font-size:12px;color:#8a7658;margin:0 0 6px">' . $e(preg_replace('/^Co się zmieniło: /u', 'ostatnie 7 dni ', $changes['title'])) . ', średnio na dzień</div><table style="border-collapse:collapse;font-size:13px;width:100%">';
            foreach ($changes['lines'] as [$k, $v, $dl]) {
                $col = ($dl === 'bez zmian' || str_starts_with($dl, 'brak')) ? '#b0a083' : '#4a3b29';   // bez ocen „lepiej/gorzej” — sama zmiana
                $ch .= '<tr><td style="padding:4px 10px 4px 0;color:#8a7658;font-family:Georgia,serif;font-style:italic">' . $e($k) . '</td><td style="padding:4px 10px 4px 0;color:#33281c;font-weight:700;white-space:nowrap">' . $e($v) . '</td><td style="padding:4px 0;color:' . $col . ';font-size:12px;white-space:nowrap">' . $e($dl) . '</td></tr>';
            }
            $ch .= '</table>';
        }
        $tr = '';
        foreach ($rows as [$k, $v]) $tr .= '<tr><td style="padding:6px 14px 6px 0;color:#8a7658;font-family:Georgia,serif;font-style:italic">' . $e($k) . '</td><td style="padding:6px 0;color:#33281c;font-weight:700">' . $e($v) . '</td></tr>';
        $html = '<!doctype html><html><body style="margin:0;padding:24px;background:#f5eddc;font-family:Arial,Helvetica,sans-serif;color:#33281c">'
            . '<div style="max-width:560px;margin:0 auto;background:#fffaf0;border:1.5px dashed #d9c7a3;border-radius:18px;overflow:hidden">'
            . '<div style="background:#3f7a54;color:#fff8e8;padding:20px 24px"><div style="font-family:Georgia,serif;font-style:italic;font-size:14px;opacity:.9">' . $e($d['brand'] . ' · ' . $d['child']) . '</div>'
            . '<div style="font-family:Georgia,serif;font-style:italic;font-weight:700;font-size:26px;margin-top:6px">' . $e($title ?? $d['title']) . '</div>'
            . '<div style="font-size:15px;font-weight:700;margin-top:4px">' . $e($subtitle ?? $d['subtitle']) . '</div></div>'
            . '<div style="padding:18px 24px">' . ($files ? '<div style="font-family:Georgia,serif;font-style:italic;font-weight:700;font-size:16px;margin:0 0 6px">Ten tydzień w skrócie</div>' : '')
            . '<table style="border-collapse:collapse;font-size:14px">' . $tr . '</table>' . $ch
            . ($files ? '<div style="font-family:Georgia,serif;font-style:italic;font-weight:700;font-size:16px;margin:18px 0 6px">W załącznikach</div>' . $fl : '<p style="font-size:13px;color:#8a7658;margin:16px 0 0">Pełny raport ze wszystkimi wpisami jest w załączniku PDF.</p>')
            . '</div></div>'
            . '<p style="max-width:560px;margin:12px auto 0;font-size:11px;color:#b0a083;text-align:center">Wysłano automatycznie ' . $e($d['generated']) . '. Wyłączenie: plik raporty-mail.cfg na hostingu (wlaczone = 0).</p>'
            . '</body></html>';
        $text = $d['brand'] . ' · ' . $d['child'] . "\n" . ($title ?? $d['title']) . ': ' . ($subtitle ?? $d['subtitle']) . "\n\n";
        foreach ($rows as [$k, $v]) $text .= $k . ': ' . $v . "\n";
        if (!empty($changes['lines'])) {
            $text .= "\n" . $changes['title'] . " (średnio na dzień):\n";
            foreach ($changes['lines'] as [$k, $v, $dl]) $text .= '- ' . $k . ': ' . $v . ($dl !== '' ? ' (' . $dl . ')' : '') . "\n";
        }
        if ($files) {
            $text .= "\nW załącznikach:\n";
            foreach ($files as $i => [$label, $info, $name]) $text .= ($i + 1) . '. ' . $label . ' — ' . $info . ' (' . $name . ")\n";
        } else {
            $text .= "\nPełny raport ze wszystkimi wpisami jest w załączniku PDF.\n";
        }
        $text .= "Wysłano automatycznie " . $d['generated'] . ".\n";
        return [$html, $text];
    }

    /* ------------------------- składanie i wysłanie ------------------------- */
    private static function hdr(string $s): string { return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }

    /** Zwraca null przy sukcesie albo opis błędu. */
    /** $files: [[nazwa pliku, zawartość, typ MIME (domyślnie application/pdf)], ...] */
    public static function send(array $c, array $to, string $subject, string $html, string $text, array $files): ?string
    {
        $b1 = 'LD-' . bin2hex(random_bytes(8)); $b2 = 'LDA-' . bin2hex(random_bytes(8));
        $host = substr(strrchr($c['from'], '@') ?: '@localhost', 1);
        $headers = [
            'From: ' . self::hdr($c['fromName']) . ' <' . $c['from'] . '>',
            'Reply-To: ' . $c['from'],
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $host . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="' . $b1 . '"',
            'X-Mailer: Lesny Dziennik',
        ];
        $body = "--$b1\r\nContent-Type: multipart/alternative; boundary=\"$b2\"\r\n\r\n"
            . "--$b2\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
            . "--$b2\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
            . "--$b2--\r\n";
        foreach ($files as $f) {
            [$fileName, $data] = $f; $mime = $f[2] ?? 'application/pdf';
            $body .= "--$b1\r\nContent-Type: $mime; name=\"$fileName\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$fileName\"\r\n\r\n"
                . chunk_split(base64_encode($data));
        }
        $body .= "--$b1--\r\n";
        if ($c['driver'] === 'smtp') return self::smtp($c, $to, self::hdr($subject), $headers, $body);
        if (!function_exists('mail')) return 'funkcja mail() jest wyłączona na tym serwerze — ustaw wysylka = "smtp"';
        $ok = @mail(implode(', ', $to), self::hdr($subject), $body, implode("\r\n", $headers), '-f' . $c['from']);
        return $ok ? null : 'serwer odrzucił list (mail() zwróciło false) — sprawdź adres nadawcy albo użyj smtp';
    }

    /** Prosty klient SMTP (SSL 465 albo STARTTLS 587, logowanie AUTH LOGIN). */
    private static function smtp(array $c, array $to, string $subject, array $headers, string $body): ?string
    {
        $s = $c['smtp'];
        if ($s['host'] === '' || $s['user'] === '') return 'brak smtp_host albo smtp_login w raporty-mail.cfg';
        $remote = ($s['secure'] === 'ssl' ? 'ssl://' : 'tcp://') . $s['host'] . ':' . $s['port'];
        $fp = @stream_socket_client($remote, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]));
        if (!$fp) return "połączenie z $remote nieudane ($errstr)";
        stream_set_timeout($fp, 30);
        $read = static function () use ($fp): array {
            $all = ''; $code = 0;
            while (($line = fgets($fp, 1024)) !== false) { $all .= $line; $code = (int)substr($line, 0, 3); if (strlen($line) < 4 || $line[3] !== '-') break; }
            return [$code, trim($all)];
        };
        $cmd = static function (string $l, array $okCodes) use ($fp, $read): ?string {
            fwrite($fp, $l . "\r\n"); [$code, $msg] = $read();
            return in_array($code, $okCodes, true) ? null : (preg_replace('/^(AUTH|PASS).*/', '$1 …', $l) . ' → ' . $msg);
        };
        try {
            [$code, $msg] = $read(); if ($code !== 220) return 'powitanie serwera: ' . $msg;
            $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
            if ($e = $cmd($ehlo, [250])) return $e;
            if ($s['secure'] === 'tls') {
                if ($e = $cmd('STARTTLS', [220])) return $e;
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return 'STARTTLS nieudane';
                if ($e = $cmd($ehlo, [250])) return $e;
            }
            if ($e = $cmd('AUTH LOGIN', [334])) return $e;
            if ($e = $cmd(base64_encode($s['user']), [334])) return 'login: ' . $e;
            fwrite($fp, base64_encode($s['pass']) . "\r\n"); [$code, $msg] = $read();
            if ($code !== 235) return 'logowanie odrzucone: ' . ($msg !== '' ? $msg : 'serwer zamknął połączenie (zły login albo hasło?)');
            if ($e = $cmd('MAIL FROM:<' . $c['from'] . '>', [250])) return $e;
            foreach ($to as $a) if ($e = $cmd('RCPT TO:<' . $a . '>', [250, 251])) return $e;
            if ($e = $cmd('DATA', [354])) return $e;
            $msgData = implode("\r\n", array_merge($headers, ['To: ' . implode(', ', $to), 'Subject: ' . $subject])) . "\r\n\r\n" . $body;
            $msgData = preg_replace('/^\./m', '..', $msgData);
            fwrite($fp, $msgData . "\r\n.\r\n"); [$code, $msg] = $read();
            if ($code !== 250) return 'serwer nie przyjął listu: ' . $msg;
            $cmd('QUIT', [221]);
            return null;
        } finally {
            fclose($fp);
        }
    }

    /* ---------------------------- stan dla strony --------------------------- */
    private static function mask(string $a): string
    {
        [$u, $d] = explode('@', $a, 2) + ['', ''];
        return mb_substr($u, 0, 2) . str_repeat('•', max(1, min(5, mb_strlen($u) - 2))) . '@' . $d;
    }
    public static function status(DateTimeImmutable $now): array
    {
        $c = self::config(); $st = self::loadState();
        $wd = ['', 'w każdy poniedziałek', 'w każdy wtorek', 'w każdą środę', 'w każdy czwartek', 'w każdy piątek', 'w każdą sobotę', 'w każdą niedzielę'];
        $plans = [];
        foreach ($c['kinds'] as $k) {
            $when = $k === 'pakiet' ? $wd[$c['weekday']] . ' o ' . $c['hour'] . ':00 — jeden list z 4 plikami: cały okres dzień po dniu, cały okres tydzień po tygodniu, ostatnie 7 dni dzień po dniu i kopia bazy danych (CSV)'
                : ($k === 'dzien' ? 'codziennie o ' . $c['hour'] . ':00 — raport z poprzedniego dnia'
                : ($k === 'tydzien' ? $wd[$c['weekday']] . ' o ' . $c['hour'] . ':00 — raport z poprzedniego tygodnia'
                : $c['monthday'] . '. dnia miesiąca o ' . $c['hour'] . ':00 — raport z poprzedniego miesiąca'));
            $last = $st['sent'][$k] ?? null;
            $plans[] = ['kind' => $k, 'name' => self::KIND_NAMES[$k], 'when' => $when,
                'next' => $c['enabled'] ? self::nextSend($k, $c, $now)->format('d.m.Y H:i') : null,
                'last' => $last ? ['at' => date('d.m.Y H:i', (int)$last['at']), 'ok' => (bool)$last['ok'] || (bool)($last['skipped'] ?? false), 'msg' => (string)$last['msg']] : null];
        }
        return ['enabled' => $c['enabled'], 'configured' => (bool)$c['emails'], 'recipients' => array_map([self::class, 'mask'], $c['emails']),
                'driver' => $c['driver'], 'plans' => $plans, 'log' => array_reverse(array_slice($st['log'], -5))];
    }
}
