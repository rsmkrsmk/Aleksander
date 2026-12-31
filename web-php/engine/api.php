<?php
/* ============================================================================
   SILNIK DANYCH — publiczne API HTTP (JSON)
   Wspolny punkt wejscia dla warstwy wizualnej (WWW) oraz — docelowo — urzadzen.
   Kontrakt endpointow 1:1 jak dotychczas. Zrodlo danych: Repository (CSV lub MySQL).

   Obslugiwane sciezki (dowolny prefiks jest obcinany do ostatniego segmentu):
     GET  /api/status | /api/entries?date= | /api/weight-series | /api/bath-calendar | /export.csv
     POST /api/entry | /api/delete-entry | /api/event | /api/send-backup
          /api/import | /api/upload-data | /api/update-feeding | /api/setting
     Noce z kamery (jakosc snu): POST /api/sleep-night | GET /api/sleep-nights?days=14
          | GET /api/sleep-night?night=RRRR-MM-DD
   ============================================================================ */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function apiCorsHeader(): void
{
    // Naglowek CORS tylko gdy SWIADOMIE skonfigurowany (Config::corsOrigin()).
    // Domyslnie pusty => API dziala same-origin (bez otwierania na inne originy).
    $origin = Config::corsOrigin();
    if ($origin !== '') header('Access-Control-Allow-Origin: ' . $origin);
}

function sendJson(int $status, array $obj): void
{
    http_response_code($status);
    header('Cache-Control: no-store, max-age=0');
    header('Content-Type: application/json; charset=utf-8');
    apiCorsHeader();
    echo json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function param(string $key, ?string $default = null): ?string
{
    if (isset($_POST[$key])) return (string)$_POST[$key];
    if (isset($_GET[$key]))  return (string)$_GET[$key];
    return $default;
}

/**
 * Zwraca [motherMl, modifiedMl] — ilosci mleka matki i modyfikowanego. Mleko mieszane
 * to obie wartosci > 0 (zapisywane jako dwa osobne wiersze). Zerowa ilosc = brak rodzaju.
 *
 * NOWY format (osobne ilosci): milkMotherMl, milkModifiedMl.
 * WSTECZNA ZGODNOSC (jedna ilosc milkMl + flagi milkMother/milkModified albo milkType):
 *   - jeden rodzaj => cala ilosc idzie do niego,
 *   - oba rodzaje (dawne "mieszane" bez osobnych ilosci) => milkMl dzielone rowno
 *     (reszta do matki), aby suma sie zgadzala.
 * 5.11.0: ilosc spoza zakresu MILK_ML_MIN..MILK_ML_MAX konczy sie bledem 400 z komunikatem
 * (dawniej 240 ml zapisywalo sie jako 200 ml bez ostrzezenia).
 */
function milkAmountsFromParams(): array
{
    $check = static function (int $v, int $min): int {
        if ($v === 0) return 0;
        if ($v < $min || $v > Config::MILK_ML_MAX) {
            sendJson(400, ['message' => 'Ilość mleka musi być od ' . Config::MILK_ML_MIN . ' do ' . Config::MILK_ML_MAX . ' ml (podano ' . $v . ' ml). Nic nie zapisano.']);
        }
        return $v;
    };
    // Preferuj nowy format z osobnymi ilosciami.
    if (param('milkMotherMl') !== null || param('milkModifiedMl') !== null) {
        return [$check((int)param('milkMotherMl', '0'), Config::MILK_ML_MIN), $check((int)param('milkModifiedMl', '0'), Config::MILK_ML_MIN)];
    }
    // Wsteczna zgodnosc: jedna ilosc + wybor rodzaju.
    $mother = param('milkMother') === '1';
    $modified = param('milkModified') === '1';
    if (!$mother && !$modified && param('milkType') !== null) {
        $mt = (string)param('milkType');
        $mother = ($mt === 'MLEKO_MATKI' || $mt === 'MLEKO_MIESZANE');
        $modified = ($mt === 'MLEKO_MODYFIKOWANE' || $mt === 'MLEKO_MIESZANE');
    }
    $ml = $check((int)param('milkMl', '0'), Config::MILK_ML_MIN);
    if ($ml === 0 || (!$mother && !$modified)) return [0, 0];
    if ($mother && $modified) {
        $half = intdiv($ml, 2);
        return [$ml - $half, $half]; // reszta do matki
    }
    return $mother ? [$ml, 0] : [0, $ml];
}

/** Minuty z jednej piersi: 0..BREAST_MIN_MAX, inaczej blad 400. */
function breastMinutes(string $key): int
{
    $v = (int)param($key, '0');
    if ($v < 0 || $v > Config::BREAST_MIN_MAX) sendJson(400, ['message' => 'Czas karmienia piersią musi być od 0 do ' . Config::BREAST_MIN_MAX . ' min. Nic nie zapisano.']);
    return $v;
}

/** Ilosc odciagnietego mleka: ML_MIN..ML_MAX, inaczej blad 400. */
function pumpedMl(): int
{
    $v = (int)param('ml', '0');
    if ($v < Config::ML_MIN || $v > Config::ML_MAX) sendJson(400, ['message' => 'Odciągnięte mleko: podaj ilość od ' . Config::ML_MIN . ' do ' . Config::ML_MAX . ' ml. Nic nie zapisano.']);
    return $v;
}

/**
 * 5.11.0: jeden zapis = wszystkie jego wiersze naraz, a odpowiedz „Zapisano” tylko wtedy, gdy naprawde sa w pliku.
 * Powtorka (podwojne dotkniecie, ponowienie po zerwanym polaczeniu) nie dodaje drugiego wpisu: strona wysyla ?key=
 * z otwartego formularza (pamietany 10 minut), a bez niego liczy sie identyczna tresc w ciagu 5 sekund.
 */
function saveRows(Repository $repo, array $rows, string $okMessage): void
{
    $key = (string)param('key', '');
    if (preg_match('/^[A-Za-z0-9_-]{6,64}$/', $key)) $r = $repo->appendMany($rows, 'k:' . $key, 600);
    else $r = $repo->appendMany($rows, 'h:' . md5(json_encode(array_map(static fn($x) => [$x[0], $x[1]->format('Y-m-d H:i'), array_slice($x, 2)], $rows))), 5);
    if ($r === 'fail') sendJson(500, ['message' => 'Nie zapisano: serwer nie mógł dopisać wpisu do pliku (brak miejsca albo praw do zapisu). Spróbuj ponownie.']);
    if ($r === 'dup') sendJson(200, ['message' => $okMessage, 'duplicate' => true]);
    sendJson(201, ['message' => $okMessage]);
}

/** camNight (skrót ostatniej pełnej nocy) i camDev (widok urządzenia) z JEDNEGO wywołania analyses(16) (B2). */
function camViews(array $entries): array
{
    try {
        $an = SleepStats::rated($entries, 16);
        $camNight = null;
        foreach (array_reverse($an) as $a) if (!empty($a['metrics']['complete'])) { $camNight = SleepStats::brief($a); break; }
        return [$camNight, SleepStats::device($entries, $an)];
    } catch (Throwable $e) {
        error_log('camViews: ' . $e->getMessage());
        return [null, null, true];   // trzeci element: blad analizy (nie zapisywac w pamieci)
    }
}

function statusCacheFile(string $name = 'status'): string { return dirname(Config::dataFile()) . '/cache/' . $name . '.json'; }

/** 5.7.0: po wysłaniu odpowiedzi sprawdza, czy należy wysłać raport e-mailem (najwyżej co 5 min). */
function mailerAfterResponse(Repository $repo, DateTimeImmutable $now): void
{
    register_shutdown_function(static function () use ($repo, $now) {
        try {
            require_once __DIR__ . '/ReportMailer.php';
            $c = ReportMailer::config();
            if (!$c['enabled']) return;
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
            @set_time_limit(300);
            ignore_user_abort(true);
            ReportMailer::tick($repo, $now);
        } catch (Throwable $e) {
            error_log('Raport e-mail (tick): ' . $e->getMessage());
        }
    });
}

/** B3: znacznik nocy z kamery i ustawien (zmienia sie po nowej nocy z t620 albo zmianie ustawienia). */
function nightsSettingsStamp(): int
{
    clearstatcache();
    $mt = static fn($f) => is_file($f) ? filemtime($f) . ':' . filesize($f) : '-';
    return crc32($mt(SleepNights::dir() . '/index.json') . '|' . $mt(Config::settingsFile()) . '|' . Live::stamp(time())) & 0x7fffffff;
}

function statusCacheKey(Repository $repo, string $timePart): string
{
    $r = $repo->revision();   // C1: bez czytania CSV (rewizja + czas modyfikacji i rozmiar pliku)
    static $ver = null; $ver ??= (int)@filemtime(__FILE__);   // po aktualizacji strony stara pamiec sie nie liczy
    return md5($ver . '|' . ($r['rev'] ?? 0) . '|' . ($r['stamp'] ?? '') . '|' . nightsSettingsStamp() . '|' . $timePart);
}

/** Pamiec odpowiedzi (B2/C3): zwraca zapisane cialo, gdy klucz sie zgadza i plik nie starszy niz $maxAge s. */
function cacheGet(string $name, string $key, int $maxAge): ?array
{
    $cf = statusCacheFile($name);
    if (!is_file($cf) || time() - (int)@filemtime($cf) >= $maxAge) return null;
    $c = json_decode((string)@file_get_contents($cf), true);
    return (is_array($c) && ($c['key'] ?? '') === $key && is_array($c['body'] ?? null)) ? $c['body'] : null;
}

function cachePut(string $name, string $key, array $body): void
{
    $cf = statusCacheFile($name);
    $dir = dirname($cf);
    if (is_dir($dir) || @mkdir($dir, 0775, true)) {
        $tmp = $cf . '.tmp' . getmypid();
        @file_put_contents($tmp, json_encode(['key' => $key, 'body' => $body], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (!@rename($tmp, $cf)) @unlink($tmp);
    }
}

/**
 * Obsluguje jedno zadanie API. $route to logiczna nazwa endpointu, np.
 * 'status','entries','weight-series','entry','delete-entry','event',
 * 'send-backup','import','setting','export.csv'. Router (ui/index.php lub
 * bezposredni engine/api.php) ustala $route i wola te funkcje.
 */
function handle_api(string $route, string $method, Repository $repo): void
{
    $now = new DateTimeImmutable();

    if ($route === 'export.csv' && $method === 'GET') {
        header('Cache-Control: no-store, max-age=0');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=karmienia.csv');
        // 5.9.0: urządzenie (firmware 5.6.0+) prosi o przyrost: ?epoch=E&from=BAJT&tail=CRC32 ostatnich 32 B.
        // Pierwsza linia odpowiedzi to opis: „#LD-PART from= size= epoch=” (dalej tylko nowe wiersze)
        // albo „#LD-FULL epoch=” (dalej cały plik). Bez ?epoch — zwykły CSV jak dotąd (strona, starsze urządzenia).
        if (isset($_GET['epoch'])) {
            if ($repo instanceof CsvRepository) {
                $t = $repo->csvTail((int)($_GET['from'] ?? 0), (int)$_GET['epoch'], (string)($_GET['tail'] ?? ''));
                if ($t !== null) { echo '#LD-PART from=' . $t['from'] . ' size=' . $t['size'] . ' epoch=' . $t['epoch'] . "\n" . $t['data']; exit; }
                echo '#LD-FULL epoch=' . $repo->csvEpoch() . "\n" . $repo->rawCsv();
                exit;
            }
            echo "#LD-FULL epoch=-1\n" . $repo->rawCsv();   // MySQL: zawsze cały plik, urządzenie nie próbuje przyrostu
            exit;
        }
        echo $repo->rawCsv();
        exit;
    }

    // 5.6.0: raporty PDF (dzień / tydzień / miesiąc / cały okres) i ich krótki opis dla zakładki Raporty
    if (($route === 'report' || $route === 'report-info') && $method === 'GET') {
        require_once __DIR__ . '/Report.php';
        $range = (string)($_GET['range'] ?? 'day');
        if (!in_array($range, Report::RANGES, true)) sendJson(400, ['message' => 'Nieznany rodzaj raportu.']);
        $date = (string)($_GET['date'] ?? '');
        $entries = $repo->allEntries();
        // 5.6.1: zakres od–do → jeden PDF z raportami kolejnych dni / tygodni / miesięcy
        if (isset($_GET['from']) || isset($_GET['to'])) {
            $fromS = (string)($_GET['from'] ?? ''); $toS = (string)($_GET['to'] ?? '');
            try {
                if ($route === 'report-info') sendJson(200, Report::seriesInfo($entries, $range, $fromS, $toS, $now));
                @set_time_limit(300);
                $s = Report::series($entries, $range, $fromS, $toS, $now, static fn() => SleepStats::rated($entries, 400));
                $pdf = Report::pdfSeries($s);
                $fname = $s['file'];
            } catch (InvalidArgumentException $e) {
                sendJson(400, ['message' => $e->getMessage()]);
            } catch (Throwable $e) {
                error_log('Raport PDF (zakres): ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
                sendJson(500, ['message' => 'Nie udało się utworzyć raportu PDF: ' . $e->getMessage()]);
            }
            header('Cache-Control: no-store, max-age=0');
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $fname . '"');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
            exit;
        }
        if ($route === 'report-info') sendJson(200, Report::info(Report::build($entries, $range, $date, $now)));
        @set_time_limit(120);
        try {
            $d = Report::build($entries, $range, $date, $now, static fn() => SleepStats::rated($entries, 400));
            $pdf = Report::pdf($d);
        } catch (Throwable $e) {
            error_log('Raport PDF: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            sendJson(500, ['message' => 'Nie udało się utworzyć raportu PDF: ' . $e->getMessage()]);
        }
        header('Cache-Control: no-store, max-age=0');
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . Report::fileName($d) . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    if ($route === 'revision' && $method === 'GET') {
        header('Cache-Control: no-store, max-age=0');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($repo->revision() + ['nrev' => nightsSettingsStamp()]);
        // 5.7.0: zapasowe sprawdzenie wysyłki raportów — tylko gdy serwer umie oddać odpowiedź
        // przed dalszą pracą (urządzenie nie czeka na tworzenie PDF)
        if (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request')) mailerAfterResponse($repo, $now);
        exit;
    }

    // 5.8.0: spostrzeżenia — co się zmieniło w tygodniu, pora zasypiania/pobudki, centyl wagi WHO, ml/kg
    if ($route === 'insights' && $method === 'GET') {
        require_once __DIR__ . '/Insights.php';
        $key = statusCacheKey($repo, $now->format('Y-m-d'));
        if (($c = cacheGet('insights', $key, 3600)) !== null) sendJson(200, $c);
        $body = Insights::all($repo->allEntries(), $now);
        cachePut('insights', $key, $body);
        sendJson(200, $body);
    }

    // 5.7.0: cykliczna wysyłka raportów PDF e-mailem — stan (adresy zamaskowane) i próbna wysyłka
    if ($route === 'report-mail' && $method === 'GET') {
        require_once __DIR__ . '/ReportMailer.php';
        sendJson(200, ReportMailer::status($now));
    }
    if ($route === 'report-mail-test' && $method === 'POST') {
        require_once __DIR__ . '/ReportMailer.php';
        @set_time_limit(300);
        ignore_user_abort(true);   // pakiet z całego okresu może trwać dłużej niż cierpliwość przeglądarki
        $r = ReportMailer::test($repo, $now);
        sendJson($r['ok'] ? 200 : 400, ['message' => $r['ok'] ? 'Próbny raport: ' . $r['msg'] : $r['msg']] + ReportMailer::status($now));
    }

    // 5.10.0: aktualizacja strony prosto z GitHuba (Diagnostyka → „Aktualizacja strony”)
    if ($route === 'update-check' && $method === 'GET') {
        require_once __DIR__ . '/Updater.php';
        sendJson(200, Updater::check(isset($_GET['force'])));
    }
    if (($route === 'update-run' || $route === 'update-undo') && $method === 'POST') {
        require_once __DIR__ . '/Updater.php';
        try {
            sendJson(200, $route === 'update-run' ? Updater::run() : Updater::undo());
        } catch (Throwable $e) {
            error_log('Aktualizacja: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            sendJson(400, ['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    if ($route === 'device' && $method === 'GET') {   // B5: lekka odpowiedź dla urządzenia ESP32 (3 pola)
        // C3: pamięć do zmiany dziennika, nocy lub ustawień (najdłużej 1 h)
        $key = statusCacheKey($repo, date('Y-m-d H'));
        if (($c = cacheGet('device', $key, 3600)) !== null) sendJson(200, $c);
        $entries = $repo->allEntries();
        [$camNight, $camDev, $camErr] = camViews($entries) + [2 => false];
        // 5.11.0: sen wg kamery z ostatnich 16 nocy (firmware 5.7.0+): „polozenie,koniec,znana pobudka,od-do|od-do;…” w minutach od 1970
        $camSleep = implode(';', array_map(static fn($n) => intdiv($n['placed'], 60) . ',' . intdiv($n['end'], 60) . ',' . ($n['known'] ? 1 : 0) . ','
            . implode('|', array_map(static fn($x) => intdiv($x[0], 60) . '-' . intdiv($x[1], 60), $n['segs'])), SleepStats::cameraSleep($entries, 16)));
        $body = ['sleepTelegram' => $repo->loadSettings()['sleepTelegram'], 'camNight' => $camNight, 'camDev' => $camDev, 'camSleep' => $camSleep] + Live::device($now->getTimestamp());
        if (!$camErr) cachePut('device', $key, $body);   // blad analizy nie zostaje w pamieci na godzine
        sendJson(200, $body);
    }

    if ($route === 'status' && $method === 'GET') {
        mailerAfterResponse($repo, $now);   // 5.7.0: zapasowe sprawdzenie wysyłki raportów (po wysłaniu odpowiedzi)
        // B2: pamięć odpowiedzi na 15 s (klucz: rewizja dziennika, pliki danych, ustawienia, noce, minuta)
        $key = statusCacheKey($repo, date('Y-m-d H:i'));
        if (($c = cacheGet('status', $key, 15)) !== null) sendJson(200, $c);
        $entries = $repo->allEntries();
        $cam = SleepStats::cameraSleepNow($entries, $now->getTimestamp(), 16);
        $latest = Domain::loadLatestEntries($entries, $now, $cam);
        $ageDays = Domain::calculateAgeDays($now);
        $ww = Domain::wakeWindowMinutes($ageDays);
        $need = Domain::sleepNeedMinutes($ageDays);
        $built = Domain::buildDayStats($entries, $now, $cam);
        $stats = $built['stats'];
        $today = $stats[0];
        $settings = $repo->loadSettings();

        $napStart = null; $napEnd = null; $sleepState = 'brak';
        if ($latest['sleepInProgress']) {
            $sleepState = 'spi';
        } elseif ($latest['lastWakeTime'] !== null) {
            $napStart = $latest['lastWakeTime']->modify('+' . $ww['minMin'] . ' minutes');
            $napEnd = $latest['lastWakeTime']->modify('+' . $ww['maxMin'] . ' minutes');
            if ($now < $napStart) $sleepState = 'czuwa';
            elseif ($now <= $napEnd) $sleepState = 'okno';
            else $sleepState = 'przekroczone';
        }
        $sleepSinceMin = ($latest['sleepInProgress'] && $latest['sleepStartedTime'] !== null)
            ? intdiv($now->getTimestamp() - $latest['sleepStartedTime']->getTimestamp(), 60) : -1;
        $wakeSinceMin = (!$latest['sleepInProgress'] && $latest['lastWakeTime'] !== null)
            ? intdiv($now->getTimestamp() - $latest['lastWakeTime']->getTimestamp(), 60) : -1;

        // D: okno nocy z plików nocy t620 (np. 20:30-06:00); bez nocy - stałe z config.php
        $nh = SleepNights::nightHours();
        $mNow = (int)$now->format('G') * 60 + (int)$now->format('i');
        [$ns, $ne] = $nh ?? [Config::NIGHT_START_HOUR * 60, Config::NIGHT_END_HOUR * 60];
        $nightActive = $ns > $ne ? ($mNow >= $ns || $mNow < $ne) : ($mNow >= $ns && $mNow < $ne);
        [$camNight, $camDev] = camViews($entries);

        $calendar = [];
        for ($i = 0; $i < 5; $i++) {
            $d = Domain::dayOffsetFromToday($i, $now); $s = $stats[$i];
            $calendar[] = [
                'date' => Domain::dateIso($d), 'label' => Domain::calendarDayTitle($d, $i),
                'feedingCount' => $s['feedingCount'], 'milkMl' => $s['milkMl'],
                'motherMilkMl' => $s['motherMilkMl'], 'modifiedMilkMl' => $s['modifiedMilkMl'], 'mixedMilkMl' => $s['mixedMilkMl'],
                'piersLeftMin' => $s['piersLeftMin'], 'piersRightMin' => $s['piersRightMin'],
                'diaperWet' => $s['diaperWet'], 'diaperDirty' => $s['diaperDirty'],
                'pumpingMl' => $s['pumpingMl'], 'vitaminD' => $s['vitaminD'], 'weightG' => $s['weightG'],
                'bathCount' => $s['bathCount'],
            ];
        }

        $body = [
            'now' => Domain::formatDateTime($now),
            'nowIso' => Domain::webDateTime($now),
            'ip' => 'panel-php',
            'age' => Domain::calculateAgeText($now),
            'developmentTip' => Domain::developmentTipForToday($now),
            'developmentDay' => $ageDays,
            'lastFeeding' => $latest['lastFeeding'],
            'lastMilk' => $latest['lastMilk'],
            'lastFeedingAgo' => $latest['lastFeedingTime'] !== null ? Domain::formatAgoText($latest['lastFeedingTime'], $now) : '',
            'lastFeedingAgeMin' => $latest['lastFeedingTime'] !== null ? intdiv($now->getTimestamp() - $latest['lastFeedingTime']->getTimestamp(), 60) : -1,
            'avgFeedingGapMin' => $latest['avgFeedingGapMin'],
            'nextFeedingIso' => $latest['nextFeedingEta'] !== null ? Domain::webDateTime($latest['nextFeedingEta']) : '',
            'longestFeedingGapMin' => $latest['longestFeedingGapMin'],
            'sleepInProgress' => $latest['sleepInProgress'],
            'sleepState' => $sleepState,
            'sleepSrc' => $latest['sleepSrc'],               // kamera | przycisk | szacunek
            'sleepEstMin' => $today['sleepEstMin'],
            'sleepSinceMin' => $sleepSinceMin,
            'wakeSinceMin' => $wakeSinceMin,
            'wakeWindowMinMin' => $ww['minMin'],
            'wakeWindowMaxMin' => $ww['maxMin'],
            'nextNapStartIso' => $napStart !== null ? Domain::webDateTime($napStart) : '',
            'nextNapEndIso' => $napEnd !== null ? Domain::webDateTime($napEnd) : '',
            'sleepDayMin' => $today['sleepDayMin'],
            'sleepNightMin' => $today['sleepNightMin'],
            'sleepNeedDayMin' => $need['day'],
            'sleepNeedNightMin' => $need['night'],
            'napCount' => $today['napCount'],
            'napTarget' => Domain::napTargetCount($ageDays),
            'sleepTelegram' => $settings['sleepTelegram'],
            'wifi' => true, 'storage' => true, 'dataFileHuge' => false, 'timeValid' => true,
            'minMl' => Config::ML_MIN, 'maxMl' => Config::ML_MAX, 'defaultMl' => Config::DEFAULT_ML,
            'milkMinMl' => Config::MILK_ML_MIN, 'milkMaxMl' => Config::MILK_ML_MAX,
            'milkStepMl' => Config::MILK_ML_STEP, 'milkDefaultMl' => Config::MILK_ML_DEFAULT,
            'birthWeightG' => Config::BIRTH_WEIGHT_G, 'lastWeightG' => $latest['lastWeightG'],
            'lastBath' => $latest['lastBath'],
            'bathIntervalDays' => Config::BATH_INTERVAL_DAYS,
            'calendar' => $calendar, 'night' => $nightActive,
            // ostatnia noc z kamery w skrócie i widok "Noc z kamery" urządzenia (jedno wywołanie analyses)
            'camNight' => $camNight,
            'camDev' => $camDev,
            'live' => Live::view($now->getTimestamp()),                    // 5.12.0: co się dzieje w łóżeczku teraz
            'camFeeds' => SleepStats::feedSuggestions($entries),          // 5.12.0: nocne wyjęcia z łóżeczka bez wpisu
            'mdns' => 'karmienie.local', 'undoWindowSec' => 60,
            'freeHeap' => 0, 'totalHeap' => 0, 'freePsram' => 0, 'totalPsram' => 0, 'maxAlloc' => 0,
            'uptimeSec' => 0, 'cpuLoad' => 0, 'minFreeHeap' => 0, 'rssi' => 0, 'httpRequests' => 0,
            'bootCount' => 0, 'watchdogResets' => 0, 'watchdogReady' => false,
            'storageDriver' => Config::storageDriver(),
            'resetReason' => 'php',
        ];
        cachePut('status', $key, $body);
        sendJson(200, $body);
    }

    if ($route === 'entries' && $method === 'GET') {
        // 5.9.0: wiele dni jednym zapytaniem — ?dates=RRRR-MM-DD,RRRR-MM-DD (do 62 dni); plik czytany raz
        $multi = param('dates');
        if ($multi !== null && $multi !== '') {
            $all = $repo->allEntries(); $days = [];
            foreach (array_slice(array_unique(explode(',', $multi)), 0, 62) as $d) {
                $d = trim($d);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
                $days[$d] = Domain::entriesForDate($all, $d);
            }
            sendJson(200, ['days' => $days]);
        }
        $date = param('date');
        if ($date === null || $date === '') sendJson(400, ['message' => 'Brakuje daty.']);
        $day = Domain::parseWebDateTime($date . 'T12:00');
        if ($day === null) sendJson(400, ['message' => 'Nieprawidłowy format daty.']);
        $target = Domain::dateIso($day);
        sendJson(200, ['date' => $target, 'entries' => Domain::entriesForDate($repo->allEntries(), $target)]);
    }

    // 5.11.0: gotowe sesje snu dla wykresow (te same co w statusie i raportach): [od, do, zrodlo k|p|s, minuty szacunku, trwa]
    if ($route === 'sleep-sessions' && $method === 'GET') {
        $all = $repo->allEntries(); $days = max(1, min(1500, (int)param('days', '60')));
        $from = $now->getTimestamp() - $days * 86400; $out = [];
        foreach (Domain::sleepSessions($all, $now->getTimestamp(), SleepStats::cameraSleepNow($all, $now->getTimestamp())) as $s) {
            if ($s['stop'] >= $from) $out[] = [$s['start'], $s['stop'], $s['src'][0], $s['est'], $s['open'] ? 1 : 0];
        }
        sendJson(200, ['now' => $now->getTimestamp(), 'sessions' => $out]);
    }

    // 5.11.0: codzienne kopie pliku danych na serwerze (panel-data/kopie)
    if ($route === 'data-backups' && $method === 'GET') {
        $l = CsvRepository::dailyBackups(); $n = count($l);
        $d = static fn(string $f) => substr(basename($f), 10, 10);
        sendJson(200, ['count' => $n, 'keep' => Config::DAILY_BACKUPS, 'first' => $n ? $d($l[0]) : null, 'last' => $n ? $d($l[$n - 1]) : null,
                       'bytes' => $n ? (int)filesize($l[$n - 1]) : 0]);
    }

    if ($route === 'weight-series' && $method === 'GET') {
        $all = $repo->allEntries();
        sendJson(200, [
            'birthWeightG' => Config::BIRTH_WEIGHT_G,
            'points' => Domain::weightSeries($all),
            // slupki tygodniowe przyrostu liczone na serwerze (bez dziur, szacunek gdy malo wazen)
            'weeks' => Domain::weightWeeks($all),
            'recent' => Domain::weightRecentTrend($all),
            'today' => Domain::calculateAgeDays(new DateTimeImmutable()),
        ]);
    }

    if ($route === 'bath-calendar' && $method === 'GET') {
        sendJson(200, Domain::bathSummary($repo->allEntries(), $now));
    }

    if ($route === 'entry' && $method === 'POST') {
        $type = param('type');
        if ($type === null || param('when') === null || param('ml') === null) sendJson(400, ['message' => 'Niepełne dane formularza.']);
        $ml = (int)param('ml', '0');
        $when = Domain::parseWebDateTime((string)param('when'));
        if ($when === null) sendJson(400, ['message' => 'Nieprawidłowy czas wpisu.']);
        // Zapis w przyszlosci nie ma sensu — odrzucamy (tolerancja +60 s).
        if ($when->getTimestamp() > (new DateTimeImmutable())->getTimestamp() + 60) sendJson(400, ['message' => 'Czas wpisu nie może być w przyszłości.']);

        if (Domain::isMilkType($type)) {
            if ($ml < Config::MILK_ML_MIN || $ml > Config::MILK_ML_MAX) sendJson(400, ['message' => 'Ilość mleka musi być od ' . Config::MILK_ML_MIN . ' do ' . Config::MILK_ML_MAX . ' ml.']);
            saveRows($repo, [[$type, $when, $ml]], 'Zapisano mleko.');
        }
        if ($type === 'WAGA') {
            if ($ml < Config::WEIGHT_MIN_G || $ml > Config::WEIGHT_MAX_G) sendJson(400, ['message' => 'Nieprawidłowa waga (w gramach).']);
            saveRows($repo, [['WAGA', $when, $ml]], 'Zapisano wagę.');
        }
        if ($type !== 'KARMIENIE') {
            if (!in_array($type, ['ODCIAGANIE', 'PIELUCHA_MOKRA', 'PIELUCHA_BRUDNA', 'WITAMINA_D', 'KAPIEL'], true)) sendJson(400, ['message' => 'Nieznany typ zdarzenia.']);
            if ($type === 'WITAMINA_D') {
                $todayS = Domain::dayStatsForOffset($repo->allEntries(), 0, $when);
                if ($todayS['vitaminD']) sendJson(200, ['message' => 'Witamina D jest już dziś zapisana.']);
            }
            saveRows($repo, [[$type, $when, $type === 'ODCIAGANIE' ? pumpedMl() : 0]], 'Zapisano.');
        }
        if ($ml !== 0) sendJson(400, ['message' => 'Karmienie piersią nie ma ilości w ml — podaj ją przy butelce.']);
        $extraMilk = param('extraMilk') === '1';
        // Mleko rozbite na DWIE osobne ilosci (mleko mieszane = obie > 0 => dwa wiersze).
        [$motherMl, $modifiedMl] = $extraMilk ? milkAmountsFromParams() : [0, 0];
        if ($extraMilk && $motherMl === 0 && $modifiedMl === 0) {
            sendJson(400, ['message' => 'Zaznacz rodzaj mleka (matki i/lub modyfikowane) i podaj ilość.']);
        }
        $rows = [['KARMIENIE', $when, 0, breastMinutes('lewaMin'), breastMinutes('prawaMin')]];
        if ($motherMl > 0)   $rows[] = ['MLEKO_MATKI', $when, $motherMl];
        if ($modifiedMl > 0) $rows[] = ['MLEKO_MODYFIKOWANE', $when, $modifiedMl];
        // Auto-sen przy karmieniu: „obudzil sie” 30 min przed i „zasnal” 60 min po. 5.11.0: to SZACUNEK (znacznik
        // w kolumnie ml) — ustepuje nocom z kamery i przyciskom; karmienie wpisane wstecz nie konczy juz trwajacego snu.
        foreach (Domain::autoSleepFor($when) as [$t, $w]) $rows[] = [$t, $w, Config::SLEEP_AUTO_MARK];
        saveRows($repo, $rows, $extraMilk ? 'Zapisano karmienie i mleko.' : 'Zapisano karmienie.');
    }

    if ($route === 'delete-entry' && $method === 'POST') {
        if (param('line') === null) sendJson(400, ['message' => 'Brakuje numeru wpisu do usunięcia.']);
        // A5: strona podaje tez date, godzine i typ — usuwamy tylko, gdy wiersz sie zgadza
        $expect = null;
        if (param('date') !== null || param('time') !== null || param('type') !== null) {
            $expect = ['date' => (string)param('date', ''), 'time' => (string)param('time', ''), 'type' => (string)param('type', '')];
        }
        // A4: przy karmieniu mozna usunac tez mleko z ta sama godzina
        $result = $repo->deleteByIndex((int)param('line'), $expect, param('withMilk') === '1');
        if (!empty($result['stale'])) sendJson(409, ['message' => 'Lista wpisów zmieniła się w międzyczasie — odśwież i spróbuj ponownie.']);
        if (!$result['ok']) sendJson(400, ['message' => 'Nie udało się usunąć wpisu.']);
        sendJson(200, ['message' => 'Usunięto: ' . ($result['removed'] ?? ''), 'removed' => $result['removed'] ?? '']);
    }

    if ($route === 'update-feeding' && $method === 'POST') {
        if (param('feedLine') === null || param('when') === null) sendJson(400, ['message' => 'Niepełne dane edycji.']);
        $when = Domain::parseWebDateTime((string)param('when'));
        if ($when === null) sendJson(400, ['message' => 'Nieprawidłowy czas karmienia.']);
        // Zapis w przyszlosci nie ma sensu — odrzucamy (tolerancja +60 s).
        if ($when->getTimestamp() > (new DateTimeImmutable())->getTimestamp() + 60) sendJson(400, ['message' => 'Czas wpisu nie może być w przyszłości.']);
        // Docelowe mleko: milkRemove=1 => brak mleka; inaczej DWIE osobne ilosci
        // (mleko mieszane = obie > 0 => dwa wiersze MLEKO_MATKI + MLEKO_MODYFIKOWANE).
        $motherMl = 0; $modifiedMl = 0;
        if (param('milkRemove') !== '1') {
            [$motherMl, $modifiedMl] = milkAmountsFromParams();
            if ($motherMl === 0 && $modifiedMl === 0) sendJson(400, ['message' => 'Zaznacz rodzaj mleka i podaj ilość albo usuń mleko.']);
        }
        $result = $repo->updateFeeding((int)param('feedLine'), $when, $motherMl, $modifiedMl);
        if (!$result['ok']) sendJson(400, ['message' => $result['message'] ?? 'Nie udało się zapisać zmian.']);
        sendJson(200, ['message' => $result['message'] ?? 'Zapisano zmiany.']);
    }

    if ($route === 'event' && $method === 'POST') {
        $type = param('type', '');
        if (!in_array($type, ['PIELUCHA_MOKRA', 'PIELUCHA_BRUDNA', 'WITAMINA_D', 'ODCIAGANIE', 'WAGA', 'SEN_START', 'SEN_STOP', 'KAPIEL'], true)) sendJson(400, ['message' => 'Nieznany typ zdarzenia.']);
        $when = new DateTimeImmutable();
        if (param('when') !== null) {
            $parsed = Domain::parseWebDateTime((string)param('when'));
            if ($parsed === null) sendJson(400, ['message' => 'Nieprawidłowy czas zdarzenia.']);
            // Zapis w przyszlosci nie ma sensu — odrzucamy (tolerancja +60 s).
            if ($parsed->getTimestamp() > (new DateTimeImmutable())->getTimestamp() + 60) sendJson(400, ['message' => 'Czas wpisu nie może być w przyszłości.']);
            $when = $parsed;
        }
        if ($type === 'WAGA') {
            $grams = (int)param('ml', '0');
            if ($grams < Config::WEIGHT_MIN_G || $grams > Config::WEIGHT_MAX_G) sendJson(400, ['message' => 'Nieprawidłowa waga (w gramach).']);
            saveRows($repo, [['WAGA', $when, $grams]], 'Zapisano wagę.');
        }
        if ($type === 'WITAMINA_D') {
            $todayS = Domain::dayStatsForOffset($repo->allEntries(), 0, $when);
            if ($todayS['vitaminD']) sendJson(200, ['message' => 'Witamina D jest już dziś zapisana.']);
        }
        saveRows($repo, [[$type, $when, $type === 'ODCIAGANIE' ? pumpedMl() : 0]], 'Zapisano.');
    }

    if ($route === 'send-backup' && $method === 'POST') {
        sendJson(400, ['message' => 'Telegram nie jest skonfigurowany (kopia testowa PHP).']);
    }

    if ($route === 'import' && $method === 'POST') {
        $raw = file_get_contents('php://input'); if ($raw === false) $raw = '';
        if ($raw === '') sendJson(400, ['message' => 'Pusty plik importu.']);
        if (strlen($raw) > Config::IMPORT_MAX_BYTES) sendJson(400, ['message' => 'Plik jest za duży (limit ' . intdiv(Config::IMPORT_MAX_BYTES, 1048576) . ' MB).']);
        $result = $repo->importCsv($raw);
        if (!$result['ok']) sendJson(400, ['message' => 'Brak poprawnych wierszy do importu.']);
        $msg = $result['skipped'] > 0
            ? "Zaimportowano {$result['imported']} wpisów. Pominięto {$result['skipped']} niepoprawnych."
            : "Zaimportowano {$result['imported']} wpisów.";
        sendJson(200, ['message' => $msg]);
    }

    if ($route === 'upload-data' && $method === 'POST') {
        // Opcjonalny token (gdy Config::uploadToken() niepusty — wymagany).
        $need = Config::uploadToken();
        if ($need !== '') {
            $got = $_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? param('token', '') ?? '';
            if (!hash_equals($need, (string)$got)) sendJson(403, ['message' => 'Brak lub błędny token wysyłki.']);
        }
        // Zrodlo pliku: multipart (pole "file") LUB surowe cialo zadania (text/csv).
        $raw = '';
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
            $raw = (string)file_get_contents($_FILES['file']['tmp_name']);
        } else {
            $raw = file_get_contents('php://input'); if ($raw === false) $raw = '';
        }
        if ($raw === '') sendJson(400, ['message' => 'Pusty plik.']);
        if (strlen($raw) > Config::IMPORT_MAX_BYTES) sendJson(400, ['message' => 'Plik jest za duży (limit ' . intdiv(Config::IMPORT_MAX_BYTES, 1048576) . ' MB).']);
        $result = $repo->replaceRawCsv($raw);
        if (!$result['ok']) sendJson(400, ['message' => $result['message'] ?? 'Nie przyjęto pliku.']);
        sendJson(200, ['message' => $result['message'], 'backup' => $result['backup'], 'lines' => $result['lines']]);
    }

    /* ---- Noce z kamery (serwer domowy t620 -> hosting), patrz engine/SleepNights.php ---- */
    if ($route === 'sleep-night' && $method === 'POST') {
        $raw = '';
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
            $raw = (string)file_get_contents($_FILES['file']['tmp_name']);
        } elseif (isset($_FILES['file']['error']) && $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            // np. plik większy niż upload_max_filesize serwera
            sendJson(400, ['message' => 'Plik nocy nie dotarł (błąd wysyłki PHP ' . (int)$_FILES['file']['error'] . ', limit serwera: ' . ini_get('upload_max_filesize') . ').']);
        } elseif (isset($_POST['dane'])) {
            $raw = (string)$_POST['dane'];
        } else {
            $raw = file_get_contents('php://input'); if ($raw === false) $raw = '';
        }
        [$code, $obj] = SleepNights::receive($raw);
        sendJson($code, $obj);
    }
    // 5.12.0: kanał na żywo z t620 (co minutę w nocy), patrz engine/Live.php
    if ($route === 'live' && $method === 'POST') {
        $raw = !empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])
            ? (string)file_get_contents($_FILES['file']['tmp_name']) : (string)($_POST['dane'] ?? file_get_contents('php://input'));
        [$code, $obj] = Live::receive($raw, $repo->allEntries(), $now->getTimestamp());
        sendJson($code, $obj);
    }
    if ($route === 'live' && $method === 'GET') sendJson(200, ['live' => Live::view($now->getTimestamp())]);
    // 5.12.0: „to nie karmienie” przy propozycji z kamery
    if ($route === 'cam-feed-dismiss' && $method === 'POST') {
        $from = (int)param('from', '0');
        if ($from <= 0 || !SleepStats::dismissFeed($from)) sendJson(400, ['message' => 'Nie zapisano. Spróbuj ponownie.']);
        sendJson(200, ['message' => 'Zapamiętane: to nie karmienie.']);
    }
    // 5.12.0: surowy plik nocy z t620 (same liczby) — do strojenia progów na prawdziwych nocach
    if ($route === 'sleep-raw' && $method === 'GET') {
        $night = (string)param('night', ''); $f = SleepNights::dir() . '/noc_' . $night . '.json';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $night) || !is_file($f)) sendJson(404, ['message' => 'Brak danych tej nocy.']);
        header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, max-age=0');
        readfile($f); exit;
    }
    if ($route === 'sleep-nights' && $method === 'GET') {
        $nights = SleepNights::recent((int)param('days', '14'));
        $an = SleepStats::rated($repo->allEntries(), max(1, count($nights) + 1));
        foreach ($nights as &$n) {
            if (isset($an[$n['night']])) { $n['brief'] = SleepStats::brief($an[$n['night']]); $n['rating'] = $n['brief']['rating']; $n['quietPct'] = $n['brief']['quietPct']; }
            elseif ($n['rating'] !== 'brak-danych') $n['rating'] = 'umiarkowana';    // indeks sprzed 5.12.0 ma stare oceny
        }
        unset($n);
        sendJson(200, ['nights' => $nights]);
    }
    if ($route === 'sleep-night' && $method === 'GET') {
        $night = (string)param('night', '');
        $d = SleepNights::detail($night);
        if ($d === null) sendJson(404, ['message' => 'Brak danych tej nocy.']);
        $an = SleepStats::rated($repo->allEntries(), 1, $night);
        $d['analysis'] = $an[$night] ?? null;
        $d['avgHeat'] = SleepStats::avgHeat($night);
        sendJson(200, $d);
    }
    if ($route === 'sleep-stats' && $method === 'GET') {
        sendJson(200, SleepStats::stats($repo->allEntries(), max(7, min(400, (int)param('days', '120')))));
    }

    if ($route === 'setting' && $method === 'POST') {
        if (param('key') !== 'sleepTelegram') sendJson(400, ['message' => 'Nieznane ustawienie.']);
        $settings = $repo->loadSettings();
        $settings['sleepTelegram'] = ((int)param('value', '0')) !== 0;
        $repo->saveSettings($settings);
        sendJson(200, ['message' => 'Zapisano.', 'sleepTelegram' => $settings['sleepTelegram']]);
    }

    sendJson(404, ['message' => 'Nie znaleziono adresu API.']);
}

/* ------------------------------------------------------------------------------
   Tryb SAMODZIELNY: jesli plik wywolano bezposrednio (np. DocumentRoot=engine/
   albo urzadzenie uderza wprost w engine/api.php?route=status), obsluz zadanie.
   Gdy plik jest tylko dolaczany (require) przez ui/index.php — nie robimy nic.
   ------------------------------------------------------------------------------ */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'OPTIONS') { // preflight CORS (tylko gdy CORS skonfigurowany)
        if (Config::corsOrigin() !== '') {
            apiCorsHeader();
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, X-Upload-Token');
        }
        http_response_code(204); exit;
    }
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    // route z ?route= lub z ostatniego segmentu sciezki (…/api/status -> status)
    $route = param('route');
    if ($route === null) {
        if (preg_match('#/export\.csv$#', $uri)) $route = 'export.csv';
        elseif (preg_match('#/api/([a-z0-9\-]+)$#', $uri, $m)) $route = $m[1];
        else $route = '';
    }
    handle_api($route, $method, make_repository());
}
