<?php
/* ============================================================================
   SILNIK DANYCH — logika domenowa (czysta, bez magazynu)
   Operuje na wpisach dostarczonych przez repozytorium. Te same reguly co firmware:
   parser CSV, wiek dziecka, statystyki dnia, sen wg Napper, rytm karmien.
   Wpis (entry) = tablica: date, time, type, ml, piersLeft, piersRight [, lineIndex].
   ============================================================================ */
declare(strict_types=1);

require_once __DIR__ . '/config.php';

final class Domain
{
    const STATS_DAY_COUNT = 8;

    /* ------------------------------- Czas / format ------------------------------- */
    public static function dateIso(DateTimeImmutable $d): string { return $d->format('Y-m-d'); }
    public static function webDateTime(DateTimeImmutable $d): string { return $d->format('Y-m-d\TH:i'); }
    public static function formatDateTime(DateTimeImmutable $d): string { return $d->format('d.m.Y H:i'); }
    private static function beginningOfDay(DateTimeImmutable $d): DateTimeImmutable { return $d->setTime(0, 0, 0); }

    public static function dayOffsetFromToday(int $daysBack, DateTimeImmutable $now): DateTimeImmutable
    {
        return self::beginningOfDay($now->setTime(12, 0, 0)->modify("-{$daysBack} day"));
    }

    public static function csvDateTimeToDate(string $dateStr, string $timeStr): ?DateTimeImmutable
    {
        if (strlen($dateStr) !== 10 || strlen($timeStr) < 5) return null;
        $y = (int)substr($dateStr, 0, 4); $mo = (int)substr($dateStr, 5, 2); $da = (int)substr($dateStr, 8, 2);
        $hh = (int)substr($timeStr, 0, 2); $mm = (int)substr($timeStr, 3, 2);
        return (new DateTimeImmutable())->setDate($y, $mo, $da)->setTime($hh, $mm, 0);
    }

    /** Znacznik czasu wpisu (jak csvDateTimeToDate, bez tworzenia obiektow; polnoc kazdej daty liczona raz). */
    public static function ts(string $date, string $time): ?int
    {
        static $mid = [];
        if (strlen($date) !== 10 || strlen($time) < 5) return null;
        $h = (int)substr($time, 0, 2); $m = (int)substr($time, 3, 2);
        if (!isset($mid[$date])) {
            $y = (int)substr($date, 0, 4); $mo = (int)substr($date, 5, 2); $d = (int)substr($date, 8, 2);
            $a = mktime(0, 0, 0, $mo, $d, $y);
            $mid[$date] = [$a, mktime(0, 0, 0, $mo, $d + 1, $y) - $a === 86400, $y, $mo, $d];
        }
        $c = $mid[$date];
        return $c[1] ? $c[0] + $h * 3600 + $m * 60 : (int)mktime($h, $m, 0, $c[3], $c[4], $c[2]);   // doba ze zmiana czasu
    }

    public static function parseWebDateTime(string $value): ?DateTimeImmutable
    {
        if (strlen($value) !== 16) return null;
        if ($value[4] !== '-' || $value[7] !== '-' || $value[10] !== 'T' || $value[13] !== ':') return null;
        foreach ([0,1,2,3,5,6,8,9,11,12,14,15] as $p) { if ($value[$p] < '0' || $value[$p] > '9') return null; }
        $y = (int)substr($value,0,4); $mo = (int)substr($value,5,2); $da = (int)substr($value,8,2);
        $hh = (int)substr($value,11,2); $mm = (int)substr($value,14,2);
        if (!checkdate($mo, $da, $y) || $hh > 23 || $mm > 59) return null;
        $d = (new DateTimeImmutable())->setDate($y, $mo, $da)->setTime($hh, $mm, 0);
        if ($d->getTimestamp() < 1735689600) return null; // < 2025-01-01 UTC (jak firmware)
        return $d;
    }

    /* ------------------------------- Wiek dziecka -------------------------------- */
    public static function birthDate(): DateTimeImmutable
    {
        return (new DateTimeImmutable())->setDate(Config::BIRTH_YEAR, Config::BIRTH_MONTH, Config::BIRTH_DAY)->setTime(12, 0, 0);
    }
    public static function calculateAgeDays(DateTimeImmutable $now): int
    {
        $diff = ($now->setTime(12,0,0)->getTimestamp() - self::birthDate()->getTimestamp()) / 86400.0;
        return (int)round($diff);
    }
    public static function calculateAgeText(DateTimeImmutable $now): string
    {
        $days = self::calculateAgeDays($now);
        if ($days < 0) return 'Wiek: data urodzenia jest w przyszłości';
        $nowNoon = $now->setTime(12,0,0); $b = self::birthDate();
        $fullMonths = ((int)$nowNoon->format('Y') - (int)$b->format('Y')) * 12 + ((int)$nowNoon->format('n') - (int)$b->format('n'));
        if ((int)$nowNoon->format('j') < (int)$b->format('j')) $fullMonths--;
        if ($fullMonths < 0) $fullMonths = 0;
        $weeks = intdiv($days, 7); $extra = $days % 7;
        return "Aleksander ma {$days} dni\n{$weeks} tyg. i {$extra} dni | {$fullMonths} mies.";
    }
    public static function developmentTipForToday(DateTimeImmutable $now): string
    {
        $days = self::calculateAgeDays($now);
        if ($days < 0) return 'Rozwój: oczekiwanie na prawidłowy czas';
        // Codzienny opis z pliku development_tips.php (dzien zycia 0..600).
        static $tips = null;
        if ($tips === null) {
            $f = __DIR__ . '/development_tips.php';
            $tips = is_file($f) ? (array)(require $f) : [];
        }
        if (isset($tips[$days]) && $tips[$days] !== '') return "Dzień {$days}: " . $tips[$days];
        return "Dzień {$days}: obserwuj rozwój, zapewnij bliskość, ruch i spokojny rytm dnia. Każde dziecko rozwija się we własnym tempie.";
    }
    public static function dayOfLifeForDate(string $isoDate): int
    {
        if (strlen($isoDate) !== 10) return -1;
        $y = (int)substr($isoDate,0,4); $mo = (int)substr($isoDate,5,2); $da = (int)substr($isoDate,8,2);
        $d = (new DateTimeImmutable())->setDate($y, $mo, $da)->setTime(12,0,0);
        return (int)round(($d->getTimestamp() - self::birthDate()->getTimestamp()) / 86400.0);
    }

    /* ------------------------------- Typy wpisow --------------------------------- */
    /** Wszystkie typy wpisow znane stronie i urzadzeniu (store.cpp). */
    const KNOWN_TYPES = ['KARMIENIE', 'MLEKO', 'MLEKO_MATKI', 'MLEKO_MODYFIKOWANE', 'MLEKO_MIESZANE',
        'PIELUCHA_MOKRA', 'PIELUCHA_BRUDNA', 'ODCIAGANIE', 'WITAMINA_D', 'WAGA', 'SEN_START', 'SEN_STOP', 'KAPIEL'];

    /** D2: wiersz CSV do importu — data RRRR-MM-DD, godzina GG:MM, znany typ, liczby. */
    public static function validCsvRow(string $line): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}),([01]\d|2[0-3]):[0-5]\d,([A-Z_]+),\s*-?\d*\s*(,\s*-?\d*\s*){0,3}$/', $line, $m)) return false;
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && in_array($m[5], self::KNOWN_TYPES, true);
    }

    /** A5: czy wpis zgadza sie z oczekiwanym (date, time, type) przeslanym przez strone. */
    public static function entryMatches(array $e, array $expect): bool
    {
        foreach (['date', 'time', 'type'] as $k) {
            if (isset($expect[$k]) && $expect[$k] !== '' && (string)$e[$k] !== (string)$expect[$k]) return false;
        }
        return true;
    }
    public static function isMilkType(string $t): bool { return $t === 'MLEKO' || $t === 'MLEKO_MATKI' || $t === 'MLEKO_MODYFIKOWANE' || $t === 'MLEKO_MIESZANE'; }
    public static function milkTypeLabel(string $t): string
    {
        if ($t === 'MLEKO_MATKI') return 'MLEKO MATKI';
        if ($t === 'MLEKO_MODYFIKOWANE') return 'MLEKO MODYFIKOWANE';
        if ($t === 'MLEKO_MIESZANE') return 'MLEKO MIESZANE';
        return 'MLEKO';
    }

    /* ---------------------- Parser / serializacja wiersza CSV -------------------- */
    public static function parseCsvLine(string $line): ?array
    {
        $first = strpos($line, ','); if ($first === false) return null;
        $second = strpos($line, ',', $first + 1); if ($second === false) return null;
        $third = strpos($line, ',', $second + 1); if ($third === false) return null;
        $e = [
            'date' => substr($line, 0, $first),
            'time' => substr($line, $first + 1, $second - $first - 1),
            'type' => substr($line, $second + 1, $third - $second - 1),
            'ml' => 0, 'piersLeft' => 0, 'piersRight' => 0,
        ];
        $fourth = strpos($line, ',', $third + 1);
        if ($fourth === false) { $e['ml'] = (int)substr($line, $third + 1); return $e; }
        $e['ml'] = (int)substr($line, $third + 1, $fourth - $third - 1);
        $fifth = strpos($line, ',', $fourth + 1);
        if ($fifth === false) { $e['piersLeft'] = (int)substr($line, $fourth + 1); return $e; }
        $e['piersLeft'] = (int)substr($line, $fourth + 1, $fifth - $fourth - 1);
        $e['piersRight'] = (int)substr($line, $fifth + 1);
        return $e;
    }

    // Buduje wiersz CSV z pol wpisu (4 lub 6 kolumn) — wspolne dla CSV i backupu MySQL.
    public static function toCsvRow(string $type, DateTimeImmutable $when, int $ml, int $piersLeft = -1, int $piersRight = -1): string
    {
        $date = $when->format('Y-m-d'); $time = $when->format('H:i');
        if ($piersLeft >= 0 || $piersRight >= 0) {
            return sprintf("%s,%s,%s,%d,%d,%d\n", $date, $time, $type, $ml, max($piersLeft, 0), max($piersRight, 0));
        }
        return sprintf("%s,%s,%s,%d\n", $date, $time, $type, $ml);
    }

    public static function describeCsvEntry(array $e): string
    {
        if (!self::isMilkType($e['type']) && $e['type'] !== 'KARMIENIE') return substr($e['date'],8,2) . '.' . substr($e['date'],5,2) . '. ' . $e['time'] . ' ' . self::entryLabel($e);
        $shortDate = substr($e['date'],8,2) . '.' . substr($e['date'],5,2) . '. ';
        $t = $shortDate . $e['time'] . ' ';
        if (self::isMilkType($e['type'])) $t .= self::milkTypeLabel($e['type']) . ' ' . $e['ml'] . ' ml';
        elseif ($e['type'] === 'KARMIENIE') { $t .= 'KARMIENIE'; if ($e['piersLeft'] > 0 || $e['piersRight'] > 0) $t .= ' L' . $e['piersLeft'] . '/P' . $e['piersRight']; }
        else $t .= $e['type'];
        return $t;
    }
    public static function formatEntryForUi(array $e): string
    {
        $datePl = substr($e['date'],8,2) . '.' . substr($e['date'],5,2) . '.' . substr($e['date'],0,4);
        if ($e['type'] === 'KARMIENIE' && $e['ml'] === 0) return "{$datePl}  {$e['time']}\nKARMIENIE";
        $prefix = self::isMilkType($e['type']) ? self::milkTypeLabel($e['type']) . ' | ' : '';
        return "{$datePl}  {$e['time']}\n{$prefix}{$e['ml']} ml";
    }

    /* --------------------------- Interpolacja Napper ----------------------------- */
    private static function interpTable(int $x, array $xs, array $ys): int
    {
        $n = count($xs); if ($n <= 0) return 0;
        if ($x <= $xs[0]) return $ys[0];
        if ($x >= $xs[$n-1]) return $ys[$n-1];
        for ($i = 1; $i < $n; $i++) {
            if ($x <= $xs[$i]) {
                $x0 = $xs[$i-1]; $x1 = $xs[$i]; $y0 = $ys[$i-1]; $y1 = $ys[$i];
                if ($x1 === $x0) return (int)$y0;
                return (int)($y0 + intdiv(($y1 - $y0) * ($x - $x0), ($x1 - $x0)));
            }
        }
        return $ys[$n-1];
    }
    public static function wakeWindowMinutes(int $ageDays): array
    {
        if ($ageDays < 0) $ageDays = 0;
        $min = self::interpTable($ageDays, Config::WAKE_WIN_AGE_DAYS, Config::WAKE_WIN_MIN_MINUTES);
        $max = self::interpTable($ageDays, Config::WAKE_WIN_AGE_DAYS, Config::WAKE_WIN_MAX_MINUTES);
        if ($max < $min) $max = $min;
        return ['minMin' => $min, 'maxMin' => $max];
    }
    public static function sleepNeedMinutes(int $ageDays): array
    {
        if ($ageDays < 0) $ageDays = 0;
        return [
            'night' => self::interpTable($ageDays, Config::SLEEP_NEED_AGE_DAYS, Config::SLEEP_NEED_NIGHT_MIN),
            'day'   => self::interpTable($ageDays, Config::SLEEP_NEED_AGE_DAYS, Config::SLEEP_NEED_DAY_MIN),
        ];
    }
    public static function napTargetCount(int $ageDays): int
    {
        if ($ageDays < 0) $ageDays = 0;
        return self::interpTable($ageDays, Config::NAP_TARGET_AGE_DAYS, Config::NAP_TARGET_NAPS);
    }
    private static function sleepHourIsNight(int $hour): bool { return $hour >= Config::SLEEP_NIGHT_START_HOUR || $hour < Config::SLEEP_NIGHT_END_HOUR; }

    /* ------------------------------ SEN (5.11.0) ---------------------------------
       Trzy zrodla, od najpewniejszego:
         kamera    — noce z kamery przy lozeczku (SleepStats::cameraSleep): zasniecie, wyjecia, pobudka,
         przycisk  — „Zasnal” / „Obudzil sie” zapisane recznie,
         szacunek  — wpisy dopisywane same przy karmieniu (pobudka 30 min przed, sen 60 min po).
       Jedna funkcja (sleepSessions) dla statusu, statystyk, raportow, spostrzezen i maila;
       urzadzenie ma te same reguly w stats.cpp (sleepScan). */

    /** Wpisy snu dopisywane przy karmieniu o godzinie $feed: [[typ, czas], ...] (szacunek). */
    public static function autoSleepFor(DateTimeImmutable $feed): array
    {
        return [['SEN_STOP', $feed->modify('-' . Config::AUTO_WAKE_BEFORE_MIN . ' minutes')],
                ['SEN_START', $feed->modify('+' . Config::AUTO_SLEEP_AFTER_MIN . ' minutes')]];
    }

    /**
     * Oznacza szacowane wpisy snu: $e['auto'] = 1. Nowe maja znacznik w kolumnie ml; starsze poznajemy po
     * ukladzie wierszy w pliku: SEN_STOP i zaraz po nim SEN_START dokladnie 90 min pozniej, albo (plik posortowany)
     * po tym, ze oba wypadaja 30 min przed i 60 min po tym samym karmieniu. Dawny dodatkowy SEN_STOP z chwili
     * zapisu karmienia (wiersz przed ta para) dostaje 'auto' = 2 i jest pomijany w obliczeniach.
     */
    public static function markAutoSleep(array $entries): array
    {
        $n = count($entries); $gap = (Config::AUTO_WAKE_BEFORE_MIN + Config::AUTO_SLEEP_AFTER_MIN) * 60;
        for ($i = 0; $i < $n; $i++) {
            $t = $entries[$i]['type'];
            if ($t !== 'SEN_START' && $t !== 'SEN_STOP') continue;
            if ($entries[$i]['ml'] === Config::SLEEP_AUTO_MARK) $entries[$i]['auto'] = 1;
            if ($t !== 'SEN_STOP' || $i + 1 >= $n || $entries[$i + 1]['type'] !== 'SEN_START') continue;
            $a = self::ts($entries[$i]['date'], $entries[$i]['time']); $b = self::ts($entries[$i + 1]['date'], $entries[$i + 1]['time']);
            if ($a === null || $b === null || $b - $a !== $gap) continue;
            $entries[$i]['auto'] = 1; $entries[$i + 1]['auto'] = 1;
            if ($i >= 2 && $entries[$i - 1]['type'] === 'SEN_STOP' && empty($entries[$i - 1]['auto'])
                && ($entries[$i - 2]['type'] === 'KARMIENIE' || self::isMilkType($entries[$i - 2]['type']))) $entries[$i - 1]['auto'] = 2;
        }
        $left = ['SEN_STOP' => [], 'SEN_START' => []]; $feeds = [];
        foreach ($entries as $i => $e) {
            if (isset($left[$e['type']])) { if (empty($e['auto'])) $left[$e['type']][self::ts($e['date'], $e['time'])] = $i; }
            elseif ($e['type'] === 'KARMIENIE') $feeds[] = self::ts($e['date'], $e['time']);
        }
        if ($left['SEN_STOP'] && $left['SEN_START']) foreach ($feeds as $f) {
            $a = $left['SEN_STOP'][$f - Config::AUTO_WAKE_BEFORE_MIN * 60] ?? null; $b = $left['SEN_START'][$f + Config::AUTO_SLEEP_AFTER_MIN * 60] ?? null;
            if ($a !== null && $b !== null) { $entries[$a]['auto'] = 1; $entries[$b]['auto'] = 1; }
        }
        return $entries;
    }

    /**
     * Sesje snu z wpisow: [['start','stop','min','open','src','est'], ...] po czasie. Czasy w sekundach, est = minuty szacunku.
     * Przycisk ma pierwszenstwo: szacowane zasniecie nie przerywa trwajacego snu i nie dziala, gdy po karmieniu ktos
     * zapisal „Zasnal”; szacowana pobudka ustepuje pobudce z przycisku; samo karmienie zawsze konczy trwajacy sen.
     * $issues (opcjonalnie): liczniki nieparzystych wpisow z przyciskow.
     */
    public static function rowSleepSessions(array $entries, int $nowTs, ?array &$issues = null): array
    {
        $issues = ['orphanStop' => 0, 'lostStart' => 0, 'tooLong' => 0];
        $ev = []; $feeds = []; $manStart = []; $manStop = [];
        $wake = Config::AUTO_WAKE_BEFORE_MIN * 60; $fall = Config::AUTO_SLEEP_AFTER_MIN * 60;
        foreach ($entries as $i => $e) {
            $start = $e['type'] === 'SEN_START';
            if (!$start && $e['type'] !== 'SEN_STOP') continue;
            $ts = self::ts($e['date'], $e['time']);
            if ($ts === null || $ts > $nowTs + 60) continue;          // szacowane „zasnal” jest zwykle w przyszlosci
            $auto = $e['auto'] ?? 0;
            if ($auto === 2) continue;
            if ($auto) {
                $f = $start ? $ts - $fall : $ts + $wake;
                $feeds[$f] = true;
                $ev[] = [$ts, $i, $start ? 's' : 'e', $f];
            } else {
                $ev[] = [$ts, $i, $start ? 'S' : 'E', 0];
                if ($start) $manStart[] = $ts; else $manStop[] = $ts;
            }
        }
        foreach ($feeds as $f => $_) if ($f <= $nowTs + 60) $ev[] = [$f, PHP_INT_MAX, 'F', $f];
        usort($ev, static fn($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        $feeds = array_keys($feeds); sort($feeds); sort($manStart); sort($manStop);
        $any = static function (array $l, int $a, int $b): bool {     // czy lista (rosnaca) ma element w [a, b]
            $lo = 0; $hi = count($l);
            while ($lo < $hi) { $m = ($lo + $hi) >> 1; if ($l[$m] < $a) $lo = $m + 1; else $hi = $m; }
            return $lo < count($l) && $l[$lo] <= $b;
        };
        $out = []; $open = null; $openAuto = false;
        $close = static function (int $stop, bool $auto) use (&$out, &$open, &$openAuto, &$issues): void {
            $min = intdiv($stop - $open, 60);
            if ($openAuto && $auto && $min < Config::AUTO_MIN_SLEEP_MIN) { $open = null; return; }
            if ($min >= 1 && $min <= Config::SLEEP_MAX_SESSION_MIN) {
                $est = $openAuto || $auto;
                $out[] = ['start' => $open, 'stop' => $stop, 'min' => $min, 'open' => false, 'src' => $est ? 'szacunek' : 'przycisk', 'est' => $est ? $min : 0];
            } elseif ($min > Config::SLEEP_MAX_SESSION_MIN) $issues['tooLong']++;
            $open = null;
        };
        foreach ($ev as [$ts, , $k, $f]) {
            if ($k === 'S') {
                if ($open !== null && !$openAuto) $issues['lostStart']++;
                $open = $ts; $openAuto = false;
            } elseif ($k === 's') {
                if ($open !== null || $any($manStart, $f + 1, $ts) || $any($feeds, $f + 1, $ts + $wake)) continue;
                $open = $ts; $openAuto = true;
            } elseif ($k === 'E') {
                if ($open === null) { $issues['orphanStop']++; continue; }
                $close($ts, false);
            } elseif ($k === 'e') {
                if ($open !== null && !$any($manStop, $ts, $f)) $close($ts, true);
            } elseif ($open !== null && $open < $ts) {
                $close($ts, true);
            }
        }
        if ($open !== null) {
            $min = intdiv($nowTs - $open, 60);
            if ($min >= 0 && $min <= Config::SLEEP_MAX_SESSION_MIN) $out[] = ['start' => $open, 'stop' => max($open, $nowTs), 'min' => $min, 'open' => true, 'src' => $openAuto ? 'szacunek' : 'przycisk', 'est' => $openAuto ? $min : 0];
        }
        return $out;
    }

    /**
     * Naklada noce z kamery na sesje z wpisow. $cam: [['placed','end','known','segs' => [[od, do], ...]], ...] po czasie.
     * Od polozenia do konca nocy liczy sie tylko kamera. Kamera pracuje do 6:00: gdy dziecko wtedy jeszcze lezy
     * ('known' = false), reszta snu po tej godzinie zostaje z wpisow. Przycisk sprzed polozenia zostaje, gdy to > 30 min.
     */
    public static function applyCameraSleep(array $sessions, array $cam): array
    {
        if (!$cam) return $sessions;
        $piece = static function (array $s, int $a, int $b): array {
            $min = intdiv($b - $a, 60);
            return ['start' => $a, 'stop' => $b, 'min' => $min, 'open' => $s['open'] && $b === $s['stop'], 'src' => $s['src'], 'est' => $s['est'] > 0 ? $min : 0];
        };
        // sesje sa rozlaczne i po czasie, wiec kazda noc podmienia tylko swoj wycinek listy
        foreach ($cam as $n) {
            $lo = 0; $hi = count($sessions);
            while ($lo < $hi) { $m = ($lo + $hi) >> 1; if ($sessions[$m]['stop'] <= $n['placed']) $lo = $m + 1; else $hi = $m; }
            $out = []; $tail = null; $to = $lo;
            for ($cnt = count($sessions); $to < $cnt && $sessions[$to]['start'] < $n['end']; $to++) {
                $s = $sessions[$to];
                $btn = $s['src'] !== 'szacunek';
                if ($btn && $n['placed'] - $s['start'] > 1800) $out[] = $piece($s, $s['start'], $n['placed']);
                if ($s['stop'] - $n['end'] >= 60 && (!$n['known'] || ($btn && $s['stop'] - $n['end'] > 1800))) $tail = $piece($s, $n['end'], $s['stop']);
            }
            $k = count($n['segs']);
            foreach ($n['segs'] as $i => [$a, $b]) {
                $min = intdiv($b - $a, 60);
                $c = ['start' => $a, 'stop' => $b, 'min' => $min, 'open' => !empty($n['open']) && $i === $k - 1, 'src' => 'kamera', 'est' => 0];   // open: noc na żywo (Live)
                if ($tail !== null && $i === $k - 1 && $b === $n['end']) {   // spi dalej po koncu pracy kamery
                    $c['stop'] = $tail['stop']; $c['min'] = $min + $tail['min']; $c['open'] = $tail['open']; $c['est'] = $tail['est']; $tail = null;
                }
                $out[] = $c;
            }
            if ($tail !== null) $out[] = $tail;
            array_splice($sessions, $lo, $to - $lo, $out);
        }
        return $sessions;
    }

    /** Wszystkie sesje snu: wpisy + noce z kamery (patrz opis wyzej). */
    public static function sleepSessions(array $entries, int $nowTs, array $cam = [], ?array &$issues = null): array
    {
        return self::applyCameraSleep(self::rowSleepSessions($entries, $nowTs, $issues), $cam);
    }

    /** Czy sesja to drzemka: zaczeta w dzien (7-21) i nie jest noca z kamery. */
    public static function isNap(array $s): bool
    {
        return $s['src'] !== 'kamera' && !self::sleepHourIsNight((int)date('G', $s['start']));
    }

    /** Minuty snu sesji wg dat: [data => [dzien, noc, w tym szacunek, w tym kamera]] (podzial na pelnych godzinach). */
    public static function sleepByDate(array $s): array
    {
        $out = []; $cur = $s['start']; $guard = 0; $estFrom = $s['est'] >= $s['min'] ? $s['start'] : $s['stop'] - $s['est'] * 60;
        while ($cur < $s['stop'] && $guard++ < 4000) {
            [$iso, $h, $mi, $se] = explode(' ', date('Y-m-d G i s', $cur));
            $next = min($s['stop'], $cur + 3600 - ((int)$mi * 60 + (int)$se));
            $seg = intdiv($next - $cur, 60);
            if ($seg > 0) {
                $out[$iso] ??= [0, 0, 0, 0];
                $out[$iso][self::sleepHourIsNight((int)$h) ? 1 : 0] += $seg;
                $est = $s['est'] > 0 && $next > $estFrom ? min($seg, intdiv($next - max($cur, $estFrom), 60)) : 0;
                $out[$iso][2] += $est;
                if ($s['src'] === 'kamera') $out[$iso][3] += $seg - $est;
            }
            $cur = $next;
        }
        return $out;
    }

    /* ------------------ Ostatnie wpisy / rytm (na liscie wpisow) ----------------- */
    // $entries: lista wpisow w kolejnosci z pliku (moze zawierac wpisy dopisane wstecz).
    // Od 5.5.0 wszystko, co zalezy od czasu, liczone jest PO CZASIE, a nie po kolejnosci wierszy
    // (tak samo jak na urzadzeniu, stats.cpp): stan snu, ostatnia waga, przerwy miedzy karmieniami.
    public static function loadLatestEntries(array $entries, DateTimeImmutable $now, array $cam = []): array
    {
        $res = [
            'lastFeeding' => 'Brak zapisanego wpisu', 'lastMilk' => 'Brak zapisanego wpisu',
            'lastFeedingTime' => null, 'lastMilkTime' => null, 'lastWeightG' => 0, 'lastBath' => null,
            'sleepInProgress' => false, 'sleepStartedTime' => null, 'lastWakeTime' => null, 'sleepSrc' => '',
            'avgFeedingGapMin' => 0, 'longestFeedingGapMin' => 0, 'todayFeedingCount' => 0, 'nextFeedingEta' => null,
        ];
        $today = self::dateIso(self::dayOffsetFromToday(0, $now));
        // Najpozniejszy wpis w ogole (Any) i najpozniejszy PRZESZLY (Past).
        // Gdy zegar cofniety, data z pliku bywa "w przyszlosci" — uzywamy Any jako
        // fallbacku, zeby "ostatnie karmienie/butelka" nigdy nie znikaly.
        $feedAny = null; $feedPast = null; $milkAny = null; $milkPast = null;
        $feedAnyText = ''; $feedPastText = '';
        $nowLimit = $now->getTimestamp() + 60;
        $todayFeeds = []; $weightTs = null; $bathDate = null;
        foreach ($entries as $idx => $e) {
            $stamp = self::csvDateTimeToDate($e['date'], $e['time']);
            if ($stamp === null) continue;
            $ts = $stamp->getTimestamp();
            if ($e['type'] === 'KARMIENIE') {
                if ($feedAny === null || $ts >= $feedAny->getTimestamp()) { $feedAny = $stamp; $feedAnyText = self::formatEntryForUi($e); }
                if ($ts <= $nowLimit && ($feedPast === null || $ts >= $feedPast->getTimestamp())) { $feedPast = $stamp; $feedPastText = self::formatEntryForUi($e); }
                if ($e['date'] === $today) { $res['todayFeedingCount']++; if ($ts <= $nowLimit) $todayFeeds[] = $ts; }
            } elseif (self::isMilkType($e['type'])) {
                if ($milkAny === null || $ts >= $milkAny->getTimestamp()) $milkAny = $stamp;
                if ($ts <= $nowLimit && ($milkPast === null || $ts >= $milkPast->getTimestamp())) $milkPast = $stamp;
            } elseif ($e['type'] === 'WAGA' && $e['ml'] > 0) {
                // B1: najnowsza waga po dacie i godzinie (waga dopisana wstecz nie zastepuje nowszej)
                if ($weightTs === null || $ts >= $weightTs) { $weightTs = $ts; $res['lastWeightG'] = $e['ml']; }
            } elseif ($e['type'] === 'KAPIEL') {
                if ($bathDate === null || strcmp($e['date'], $bathDate) >= 0) $bathDate = $e['date'];
            }
        }
        $res['lastBath'] = $bathDate;
        // 5.11.0: stan snu z tych samych sesji, co statystyki i raporty (kamera > przycisk > szacunek).
        foreach (self::sleepSessions($entries, $now->getTimestamp(), $cam) as $ss) {
            $res['sleepSrc'] = $ss['est'] > 0 ? 'szacunek' : $ss['src'];
            if ($ss['open']) { $res['sleepInProgress'] = true; $res['sleepStartedTime'] = $now->setTimestamp($ss['start']); }
            else $res['lastWakeTime'] = $now->setTimestamp($ss['stop']);
        }
        // Wybor "ostatniego": preferujemy najpozniejszy PRZESZLY; jesli zegar cofniety
        // (brak przeszlych), uzywamy najpozniejszego ogolem — "ostatnie" nigdy nie znika.
        if ($feedPast !== null) { $res['lastFeeding'] = $feedPastText; $res['lastFeedingTime'] = $feedPast; }
        elseif ($feedAny !== null) { $res['lastFeeding'] = $feedAnyText; $res['lastFeedingTime'] = $feedAny; }
        // 5.11.0: butelka z mlekiem mieszanym to dwa wiersze z ta sama godzina — pokazujemy sume
        $milk = $milkPast ?? $milkAny;
        if ($milk !== null) { $res['lastMilk'] = self::bottleText($entries, $milk); $res['lastMilkTime'] = $milk; }
        // B2: przerwy miedzy dzisiejszymi karmieniami PO CZASIE; najdluzsza obejmuje tez trwajaca
        // przerwe od ostatniego karmienia, o ile to karmienie bylo dzisiaj (tak samo na urzadzeniu).
        sort($todayFeeds);
        $sumGap = 0; $gapCount = 0;
        for ($i = 1, $n = count($todayFeeds); $i < $n; $i++) {
            $gap = intdiv($todayFeeds[$i] - $todayFeeds[$i - 1], 60);
            if ($gap > 0) { $sumGap += $gap; $gapCount++; if ($gap > $res['longestFeedingGapMin']) $res['longestFeedingGapMin'] = $gap; }
        }
        if ($todayFeeds) {
            $ongoing = intdiv($now->getTimestamp() - end($todayFeeds), 60);
            if ($ongoing > $res['longestFeedingGapMin']) $res['longestFeedingGapMin'] = $ongoing;
        }
        if ($gapCount >= 1) $res['avgFeedingGapMin'] = intdiv($sumGap, $gapCount);
        if ($res['lastFeedingTime'] !== null) $res['nextFeedingEta'] = $res['lastFeedingTime']->modify('+' . Config::COUNTER_BLINK_MIN . ' minutes');
        return $res;
    }

    /** Opis butelki z danej minuty: suma wszystkich wierszy mleka z tym czasem. */
    private static function bottleText(array $entries, DateTimeImmutable $t): string
    {
        $d = $t->format('Y-m-d'); $hm = $t->format('H:i'); $sum = 0; $types = []; $one = null;
        foreach ($entries as $e) {
            if ($e['date'] !== $d || $e['time'] !== $hm || !self::isMilkType($e['type'])) continue;
            $sum += $e['ml']; $types[$e['type']] = true; $one = $e;
        }
        if ($one === null) return 'Brak zapisanego wpisu';
        $one['ml'] = $sum;
        if (count($types) > 1) $one['type'] = 'MLEKO_MIESZANE';
        return self::formatEntryForUi($one);
    }

    /* --------------------------- Statystyki dnia --------------------------------- */
    private static function emptyDaySummary(): array
    {
        return ['feedingCount'=>0,'milkCount'=>0,'milkMl'=>0,'motherMilkMl'=>0,'modifiedMilkMl'=>0,'mixedMilkMl'=>0,
            'piersLeftMin'=>0,'piersRightMin'=>0,'diaperWet'=>0,'diaperDirty'=>0,'pumpingMl'=>0,
            'vitaminD'=>false,'weightG'=>0,'sleepDayMin'=>0,'sleepNightMin'=>0,'sleepEstMin'=>0,'napCount'=>0,'bathCount'=>0];
    }
    public static function buildDayStats(array $entries, DateTimeImmutable $now, array $cam = []): array
    {
        $iso = []; $days = []; $stats = [];
        for ($i = 0; $i < self::STATS_DAY_COUNT; $i++) {
            $d = self::dayOffsetFromToday($i, $now); $days[$i] = $d; $iso[$i] = self::dateIso($d); $stats[$i] = self::emptyDaySummary();
        }
        $idx = array_flip($iso); $first = $days[self::STATS_DAY_COUNT - 1]->getTimestamp();
        foreach (self::sleepSessions($entries, $now->getTimestamp(), $cam) as $ss) {
            if ($ss['stop'] < $first) continue;
            foreach (self::sleepByDate($ss) as $d => [$dm, $nm, $em]) if (isset($idx[$d])) {
                $i = $idx[$d]; $stats[$i]['sleepDayMin'] += $dm; $stats[$i]['sleepNightMin'] += $nm; $stats[$i]['sleepEstMin'] += $em;
            }
            $d = date('Y-m-d', $ss['start']);
            if (isset($idx[$d]) && $ss['min'] >= 1 && self::isNap($ss)) $stats[$idx[$d]]['napCount']++;
        }
        $wAt = [];
        foreach ($entries as $e) {
            if ($e['type'] === 'SEN_START' || $e['type'] === 'SEN_STOP') continue;
            if (isset($idx[$e['date']])) {
                $i = $idx[$e['date']];
                $s = &$stats[$i];
                if ($e['type'] === 'KARMIENIE') { $s['feedingCount']++; $s['piersLeftMin'] += $e['piersLeft']; $s['piersRightMin'] += $e['piersRight']; }
                elseif (self::isMilkType($e['type'])) { $s['milkCount']++; $s['milkMl'] += $e['ml']; if ($e['type'] === 'MLEKO_MATKI') $s['motherMilkMl'] += $e['ml']; elseif ($e['type'] === 'MLEKO_MODYFIKOWANE') $s['modifiedMilkMl'] += $e['ml']; elseif ($e['type'] === 'MLEKO_MIESZANE') $s['mixedMilkMl'] += $e['ml']; }
                elseif ($e['type'] === 'PIELUCHA_MOKRA') $s['diaperWet']++;
                elseif ($e['type'] === 'PIELUCHA_BRUDNA') $s['diaperDirty']++;
                elseif ($e['type'] === 'ODCIAGANIE') $s['pumpingMl'] += $e['ml'];
                elseif ($e['type'] === 'WITAMINA_D') $s['vitaminD'] = true;
                elseif ($e['type'] === 'WAGA') { if (strcmp($e['time'], $wAt[$i] ?? '') >= 0) { $wAt[$i] = $e['time']; $s['weightG'] = $e['ml']; } }
                elseif ($e['type'] === 'KAPIEL') $s['bathCount']++;
                unset($s);
            }
        }
        return ['iso' => $iso, 'days' => $days, 'stats' => $stats];
    }
    public static function dayStatsForOffset(array $entries, int $offset, DateTimeImmutable $now): array
    {
        $r = self::buildDayStats($entries, $now);
        return $r['stats'][$offset] ?? self::emptyDaySummary();
    }
    public static function calendarDayTitle(DateTimeImmutable $d, int $index): string
    {
        $dd = $d->format('d.m.Y');
        if ($index === 0) return "DZISIAJ - {$dd}";
        if ($index === 1) return "WCZORAJ - {$dd}";
        if ($index === 2) return "2 DNI TEMU - {$dd}";
        return "{$index} DNI TEMU - {$dd}";
    }
    public static function formatAgoText(?DateTimeImmutable $then, DateTimeImmutable $now): string
    {
        if ($then === null) return '';
        $delta = $now->getTimestamp() - $then->getTimestamp();
        if ($delta < -60) return 'w przyszłości';
        if ($delta < 0) $delta = 0;
        $h = intdiv($delta, 3600); $m = intdiv($delta % 3600, 60);
        return $h === 0 ? "{$m} min temu" : "{$h} godz. {$m} min temu";
    }

    /** Nazwa wpisu na listach; szacowany sen jest podpisany. */
    private static function entryLabel(array $e): string
    {
        if (self::isMilkType($e['type'])) return self::milkTypeLabel($e['type']);
        if ($e['type'] === 'SEN_START' || $e['type'] === 'SEN_STOP') return ($e['type'] === 'SEN_START' ? 'ZASNĄŁ' : 'OBUDZIŁ SIĘ') . (!empty($e['auto']) ? ' (szacunek)' : '');
        return ['PIELUCHA_MOKRA' => 'PIELUCHA MOKRA', 'PIELUCHA_BRUDNA' => 'PIELUCHA BRUDNA', 'ODCIAGANIE' => 'ODCIĄGANIE', 'WITAMINA_D' => 'WITAMINA D', 'KAPIEL' => 'KĄPIEL'][$e['type']] ?? $e['type'];
    }

    // Buduje wpisy pod /api/entries (label + fizyczny lineIndex).
    public static function entriesForDate(array $entries, string $targetDate): array
    {
        $out = [];
        foreach ($entries as $e) {
            if (strncmp($e['date'], $targetDate, strlen($targetDate)) !== 0) continue;
            $out[] = [
                'date' => $e['date'], 'time' => $e['time'], 'type' => $e['type'],
                'label' => self::entryLabel($e),
                'ml' => ($e['type'] === 'SEN_START' || $e['type'] === 'SEN_STOP') ? 0 : $e['ml'], 'piersLeftMin' => $e['piersLeft'], 'piersRightMin' => $e['piersRight'],
                'lineIndex' => $e['lineIndex'] ?? -1,
            ] + (!empty($e['auto']) ? ['auto' => $e['auto']] : []);
        }
        // 5.11.0: po godzinie (wpis dopisany wstecz trafia na swoje miejsce), a w tej samej minucie jak w pliku
        usort($out, static fn($a, $b) => strcmp($a['time'], $b['time']) ?: $a['lineIndex'] <=> $b['lineIndex']);
        return $out;
    }
    // Podsumowanie kapieli dla mini kalendarza: dni z kapiela (bez godzin), ostatnia
    // kapiel i planowana nastepna (ostatnia + BATH_INTERVAL_DAYS). daysToNext < 0 =
    // kapiel zalegla. Wpisy moga byc w dowolnej kolejnosci (sortujemy po dacie).
    public static function bathSummary(array $entries, DateTimeImmutable $now): array
    {
        $set = [];
        foreach ($entries as $e) {
            if (($e['type'] ?? '') === 'KAPIEL' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$e['date'])) {
                $set[$e['date']] = true;
            }
        }
        $dates = array_keys($set);
        sort($dates);
        $interval = Config::BATH_INTERVAL_DAYS;
        $today = $now->format('Y-m-d');
        $res = [
            'intervalDays' => $interval, 'today' => $today, 'dates' => $dates,
            'last' => null, 'next' => null, 'daysSinceLast' => null, 'daysToNext' => null,
        ];
        if ($dates) {
            $last = end($dates);
            $lastD = new DateTimeImmutable($last . ' 00:00:00');
            $todayD = new DateTimeImmutable($today . ' 00:00:00');
            $next = $lastD->modify('+' . $interval . ' days');
            $res['last'] = $last;
            $res['next'] = $next->format('Y-m-d');
            $res['daysSinceLast'] = (int)$lastD->diff($todayD)->format('%r%a');
            $res['daysToNext'] = (int)$todayD->diff($next)->format('%r%a');
        }
        return $res;
    }

    public static function weightSeries(array $entries): array
    {
        $points = [];
        foreach ($entries as $e) {
            if ($e['type'] !== 'WAGA') continue;
            $dol = self::dayOfLifeForDate($e['date']); if ($dol < 0) continue;
            $points[] = ['day' => $dol, 'date' => $e['date'], 'g' => $e['ml'], 't' => $e['time']];
        }
        usort($points, static fn($a, $b) => strcmp($a['date'] . $a['t'], $b['date'] . $b['t']));   // wazenie dopisane wstecz na swoim miejscu
        return array_map(static fn($p) => ['day' => $p['day'], 'date' => $p['date'], 'g' => $p['g']], $points);
    }

    /* ------------------------- Przyrost wagi: slupki tygodniowe -------------------------
       Jeden slupek na KAZDY tydzien zycia od 1 do tygodnia ostatniego wazenia — bez dziur.
       Wartosc (g/dzien) to trend z pomiarow (regresja liniowa), bo pojedyncze wazenia roznia
       sie nawet o 100 g. Okno zaczyna sie od +-7 dni wokol srodka tygodnia; gdy brakuje
       wazen, okno rosnie (+-10, 14, 21 dni), a w ostatecznosci wartosc wynika z dwoch
       najblizszych wazen przed i po tygodniu. Takie tygodnie sa oznaczone jako szacunek.
       Waga urodzeniowa (dzien 0) jest punktem startowym, gdy tego dnia nie bylo wazenia. */
    private static function gainSlope(array $pts, float $from, float $to): ?array
    {
        $w = array_values(array_filter($pts, static fn($p) => $p['day'] >= $from && $p['day'] <= $to));
        $n = count($w);
        if ($n < 2 || $w[$n - 1]['day'] - $w[0]['day'] < 5) return null;
        $mx = array_sum(array_column($w, 'day')) / $n;
        $my = array_sum(array_column($w, 'g')) / $n;
        $sxy = 0.0; $sxx = 0.0;
        foreach ($w as $p) { $sxy += ($p['day'] - $mx) * ($p['g'] - $my); $sxx += ($p['day'] - $mx) ** 2; }
        return $sxx > 0 ? ['v' => $sxy / $sxx, 'n' => $n] : null;
    }

    /** Referencyjny dzienny przyrost (g/dzien) wg wieku: 25-30 (0-3 mies.), 15-20 (3-6), potem 10-15. */
    public static function gainBandPerDay(int $day): ?array
    {
        if ($day < Config::GAIN_DISCHARGE_DAY) return null;
        if ($day < Config::GAIN_P1_END_DAY) return ['lo' => 25, 'hi' => 30];
        if ($day < Config::GAIN_P2_END_DAY) return ['lo' => 15, 'hi' => 20];
        return ['lo' => 10, 'hi' => 15];
    }

    /** Pomiary wagi usrednione per dzien zycia, posortowane; z waga urodzeniowa jako dniem 0. */
    public static function weightPointsByDay(array $entries): array
    {
        $byDay = [];
        foreach ($entries as $e) {
            if ($e['type'] !== 'WAGA' || $e['ml'] <= 0) continue;
            $dol = self::dayOfLifeForDate($e['date']); if ($dol < 0) continue;
            $byDay[$dol][] = (int)$e['ml'];
        }
        ksort($byDay);
        $pts = [];
        if (!isset($byDay[0])) $pts[] = ['day' => 0, 'g' => Config::BIRTH_WEIGHT_G];
        foreach ($byDay as $d => $gs) $pts[] = ['day' => (int)$d, 'g' => array_sum($gs) / count($gs)];
        return $pts;
    }

    /** Trend przyrostu w oknie [from, to] z poszerzaniem okna; null gdy nie da sie policzyc. */
    private static function gainTrend(array $pts, float $center, float $half): ?array
    {
        foreach ([$half, $half + 3, $half + 7, $half + 14] as $i => $h) {
            $s = self::gainSlope($pts, $center - $h, $center + $h);
            if ($s !== null) return ['v' => $s['v'], 'n' => $s['n'], 'est' => $i > 0];
        }
        // dwa najblizsze wazenia: ostatnie przed srodkiem i pierwsze po nim (albo dwa ostatnie)
        $before = null; $after = null;
        foreach ($pts as $p) {
            if ($p['day'] <= $center) $before = $p;
            elseif ($after === null) $after = $p;
        }
        if ($before !== null && $after === null) {
            $n = count($pts);
            for ($j = $n - 2; $j >= 0; $j--) if ($pts[$n - 1]['day'] - $pts[$j]['day'] >= 2) { $before = $pts[$j]; $after = $pts[$n - 1]; break; }
        }
        if ($before === null || $after === null || $after['day'] - $before['day'] < 2) return null;
        return ['v' => ($after['g'] - $before['g']) / ($after['day'] - $before['day']), 'n' => 2, 'est' => true];
    }

    public static function weightWeeks(array $entries, int $maxWeeks = 26): array
    {
        $pts = self::weightPointsByDay($entries);
        if (count($pts) < 2) return [];
        $lastDay = (int)$pts[count($pts) - 1]['day'];
        $birth = self::birthDate()->setTime(12, 0, 0);
        $weeks = [];
        for ($k = 1; $k * 7 <= $lastDay; $k++) {
            $center = $k * 7 + 3.5;
            $t = self::gainTrend($pts, $center, 7.0);
            $weeks[] = [
                'k' => $k,
                'dayFrom' => $k * 7, 'dayTo' => $k * 7 + 6,
                'dateFrom' => $birth->modify('+' . ($k * 7) . ' days')->format('Y-m-d'),
                'dateTo' => $birth->modify('+' . ($k * 7 + 6) . ' days')->format('Y-m-d'),
                'gPerDay' => $t === null ? null : (int)round($t['v']),
                'estimated' => $t !== null && $t['est'],
                'points' => $t['n'] ?? 0,
                'partial' => ($k * 7 + 7 > $lastDay),
                'band' => self::gainBandPerDay((int)round($center)),
            ];
        }
        return array_slice($weeks, -$maxWeeks);
    }

    /** Trend z ostatnich ~14 dni (do kafelka), z tym samym poszerzaniem okna. */
    public static function weightRecentTrend(array $entries): ?array
    {
        $pts = self::weightPointsByDay($entries);
        if (count($pts) < 2) return null;
        $last = (int)$pts[count($pts) - 1]['day'];
        $t = self::gainTrend($pts, $last - 7, 7.0);
        return $t === null ? null : ['gPerDay' => (int)round($t['v']), 'estimated' => $t['est'], 'band' => self::gainBandPerDay($last)];
    }
}
