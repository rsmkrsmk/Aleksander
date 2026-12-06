<?php
/* ============================================================================
   SPOSTRZEŻENIA (od 5.8.0) — GET /api/insights
     week    „Co się zmieniło w tym tygodniu”: ostatnie 7 pełnych dni vs 7 wcześniejszych
     rhythm  stałość pory zasypiania na noc i porannej pobudki (ostatnie 8 tygodni)
     centile dokładny centyl wagi wg siatek WHO (chłopcy, metoda LMS)
     milkKg  mleko z butelki w ml na kg wagi na dobę (ostatnie 4 tygodnie)
   Liczone z tych samych danych i reguł co raporty (Report::build).
   ============================================================================ */
declare(strict_types=1);

final class Insights
{
    /* WHO Child Growth Standards, weight-for-age, CHŁOPCY 0–24 mies.: [L, M (kg), S] dla pełnych miesięcy.
       Źródło: WHO (2006), tabele LMS — te same co CDC „WHO Growth Charts Data files”. */
    const WFA_BOYS = [
        [0.3487, 3.3464, 0.14602], [0.2297, 4.4709, 0.13395], [0.1970, 5.5675, 0.12385], [0.1738, 6.3762, 0.11727],
        [0.1553, 7.0023, 0.11316], [0.1395, 7.5105, 0.11080], [0.1257, 7.9340, 0.10958], [0.1134, 8.2970, 0.10902],
        [0.1021, 8.6151, 0.10882], [0.0917, 8.9014, 0.10881], [0.0820, 9.1649, 0.10891], [0.0730, 9.4122, 0.10906],
        [0.0644, 9.6479, 0.10925], [0.0563, 9.8749, 0.10949], [0.0487, 10.0953, 0.10976], [0.0413, 10.3108, 0.11007],
        [0.0343, 10.5228, 0.11041], [0.0275, 10.7319, 0.11079], [0.0211, 10.9385, 0.11119], [0.0148, 11.1430, 0.11164],
        [0.0087, 11.3462, 0.11211], [0.0029, 11.5486, 0.11261], [-0.0028, 11.7504, 0.11314], [-0.0083, 11.9514, 0.11369],
        [-0.0137, 12.1515, 0.11426],
    ];
    /* Orientacyjna dobowa ilość mleka modyfikowanego (ml/kg/dobę) przy karmieniu wyłącznie butelką:
       5 dni–3 mies. 150, 3–6 mies. 120, 6–12 mies. 100 (wytyczne dla mleka modyfikowanego). */
    const MILK_REF = [[91, 150], [182, 120], [366, 100]];
    const CENTILE_LINES = [3, 15, 50, 85, 97];

    public static function all(array $entries, DateTimeImmutable $now): array
    {
        require_once __DIR__ . '/Report.php';
        $today = $now->setTime(0, 0, 0);
        $iso = static fn(DateTimeImmutable $d) => $d->format('Y-m-d');
        $yest = $today->modify('-1 day');
        // jeden przebieg na 8 tygodni (dni + sesje snu) dla rytmu i ml/kg
        $wide = Report::build($entries, 'day', '', $now, null, [$iso($today->modify('-57 days')), $iso($today)]);
        $rhythm = self::rhythm($wide['sessions'], $today);
        $weights = self::weightPoints($entries);
        $milk = self::milkPerKg($wide['days'], $weights, $yest);
        $centile = self::centiles($weights);
        $week = self::weekChanges($entries, $now, $yest, $rhythm, $milk);
        return ['week' => $week, 'rhythm' => $rhythm, 'centile' => $centile, 'milkKg' => $milk, 'generated' => $now->format('Y-m-d H:i')];
    }

    /* ----------------------------- waga i centyle ----------------------------- */
    /** Punkty wagi: urodzenie + każde ważenie (posortowane), z wiekiem w dniach. */
    public static function weightPoints(array $entries): array
    {
        $pts = [['date' => Domain::birthDate()->format('Y-m-d'), 'day' => 0, 'g' => Config::BIRTH_WEIGHT_G, 'birth' => true]];
        $ws = [];
        foreach ($entries as $e) if ($e['type'] === 'WAGA' && (int)$e['ml'] > 0 && Domain::csvDateTimeToDate($e['date'], $e['time']) !== null) $ws[] = $e;
        usort($ws, static fn($a, $b) => strcmp($a['date'] . $a['time'], $b['date'] . $b['time']));
        foreach ($ws as $e) {
            $day = Domain::dayOfLifeForDate($e['date']);
            if ($day < 0) continue;
            $pts[] = ['date' => $e['date'], 'time' => $e['time'], 'day' => $day, 'g' => (int)$e['ml'], 'birth' => false];
        }
        return $pts;
    }
    /** L, M, S dla wieku w dniach (interpolacja między miesiącami; WHO: miesiąc = 30,4375 dnia). */
    public static function lms(float $days): array
    {
        $m = max(0.0, $days / 30.4375);
        $i = (int)floor($m);
        if ($i >= count(self::WFA_BOYS) - 1) return self::WFA_BOYS[count(self::WFA_BOYS) - 1];
        $f = $m - $i; $a = self::WFA_BOYS[$i]; $b = self::WFA_BOYS[$i + 1];
        return [$a[0] + ($b[0] - $a[0]) * $f, $a[1] + ($b[1] - $a[1]) * $f, $a[2] + ($b[2] - $a[2]) * $f];
    }
    public static function zScore(float $kg, float $days): float
    {
        [$L, $M, $S] = self::lms($days);
        return abs($L) < 1e-9 ? log($kg / $M) / $S : (pow($kg / $M, $L) - 1) / ($L * $S);
    }
    /** Waga (kg) dla danego z (do linii centylowych). */
    public static function kgAtZ(float $z, float $days): float
    {
        [$L, $M, $S] = self::lms($days);
        return abs($L) < 1e-9 ? $M * exp($S * $z) : $M * pow(1 + $L * $S * $z, 1 / $L);
    }
    /** Dystrybuanta rozkładu normalnego (dokładność ~1e-7). */
    public static function phi(float $z): float
    {
        $t = 1 / (1 + 0.2316419 * abs($z));
        $d = 0.3989422804014327 * exp(-$z * $z / 2);
        $p = $d * $t * (0.319381530 + $t * (-0.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));
        return $z > 0 ? 1 - $p : $p;
    }
    public static function zForPct(float $pct): float
    {
        // odwrotność phi metodą bisekcji (dla linii 3/15/50/85/97)
        $lo = -5; $hi = 5;
        for ($i = 0; $i < 60; $i++) { $mid = ($lo + $hi) / 2; if (self::phi($mid) * 100 < $pct) $lo = $mid; else $hi = $mid; }
        return ($lo + $hi) / 2;
    }

    public static function centiles(array $pts): array
    {
        $out = [];
        foreach ($pts as $p) {
            $z = self::zScore($p['g'] / 1000, (float)$p['day']);
            $out[] = $p + ['z' => round($z, 2), 'pct' => round(self::phi($z) * 100, 1)];
        }
        $last = $out[count($out) - 1];
        $birth = $out[0];
        // zmiana w ostatnich ~4 tygodniach: ważenie najbliższe 28 dniom przed ostatnim
        $ref = null;
        foreach ($out as $p) if ($p['day'] <= $last['day'] - 21) $ref = $p;
        $lines = [];
        foreach (self::CENTILE_LINES as $c) $lines[] = ['pct' => $c, 'z' => round(self::zForPct($c), 3)];
        return [
            'sex' => 'M', 'standard' => 'WHO 2006, chłopcy',
            'points' => $out, 'last' => count($out) > 1 ? $last : null, 'birth' => $birth,
            'ref4w' => ($ref && count($out) > 1 && $ref !== $last) ? $ref : null,
            'lines' => $lines, 'beyond24m' => $last['day'] > 730,
        ];
    }
    /** Waga w gramach w danym dniu życia: interpolacja liniowa między ważeniami (po ostatnim — ostatnia waga). */
    public static function weightAt(array $pts, int $day): ?float
    {
        $prev = null;
        foreach ($pts as $p) {
            if ($p['day'] === $day) return (float)$p['g'];
            if ($p['day'] > $day) {
                if ($prev === null) return (float)$p['g'];
                return $prev['g'] + ($p['g'] - $prev['g']) * ($day - $prev['day']) / max(1, $p['day'] - $prev['day']);
            }
            $prev = $p;
        }
        return $prev ? (float)$prev['g'] : null;
    }

    /* ------------------------------ ml / kg / doba ----------------------------- */
    public static function milkRef(int $day): ?int
    {
        if ($day < 5) return null;
        foreach (self::MILK_REF as [$upTo, $v]) if ($day < $upTo) return $v;
        return null;
    }
    public static function milkPerKg(array $days, array $pts, DateTimeImmutable $yest): array
    {
        $rows = [];
        $from = $yest->modify('-27 days')->format('Y-m-d'); $to = $yest->format('Y-m-d');
        foreach ($days as $d) {
            if (strcmp($d['date'], $from) < 0 || strcmp($d['date'], $to) > 0) continue;
            $day = Domain::dayOfLifeForDate($d['date']);
            $g = self::weightAt($pts, $day);
            $kg = $g ? $g / 1000 : null;
            $breast = $d['breastL'] + $d['breastR'];
            $rows[] = ['date' => $d['date'], 'day' => $day, 'ml' => $d['milkMl'], 'bottles' => $d['bottles'], 'kg' => $kg ? round($kg, 2) : null,
                'mlKg' => ($kg && $d['milkMl'] > 0) ? round($d['milkMl'] / $kg) : null, 'breastMin' => $breast, 'feeds' => $d['feeds'],
                'entries' => $d['entries'], 'ref' => self::milkRef(max(0, $day))];
        }
        $last7 = array_slice(array_values(array_filter($rows, static fn($r) => $r['mlKg'] !== null)), -7);
        $avg = $last7 ? (int)round(array_sum(array_column($last7, 'mlKg')) / count($last7)) : null;
        $avgMl = $last7 ? (int)round(array_sum(array_column($last7, 'ml')) / count($last7)) : null;
        $breastDays = count(array_filter(array_slice($rows, -7), static fn($r) => $r['breastMin'] > 0));
        $nowDay = Domain::dayOfLifeForDate($to);
        return ['days' => $rows, 'avg7' => $avg, 'avgMl7' => $avgMl, 'ref' => self::milkRef(max(0, $nowDay)),
                'breastDays7' => $breastDays, 'kgNow' => ($g = self::weightAt($pts, $nowDay)) ? round($g / 1000, 2) : null];
    }

    /* --------------------------- pora zasypiania/pobudki ---------------------------- */
    /**
     * Dla każdego wieczoru D: zaśnięcie na noc = początek pierwszego snu między 18:00 a 3:00,
     * po którym w ciągu 6 h dziecko śpi łącznie co najmniej 3 h (tak odróżniamy noc od wieczornej drzemki).
     * Pobudka = koniec ostatniego snu zaczętego od zaśnięcia do 8:00, kończącego się między 4:00 a 12:00.
     */
    public static function rhythm(array $sessions, DateTimeImmutable $today): array
    {
        $closed = array_values(array_filter($sessions, static fn($s) => !$s['open']));
        usort($closed, static fn($a, $b) => $a['start'] <=> $b['start']);
        $sleepIn = static function (int $a, int $b) use ($closed): int {
            $m = 0;
            foreach ($closed as $s) { $o = min($b, $s['stop']) - max($a, $s['start']); if ($o > 0) $m += $o; }
            return intdiv($m, 60);
        };
        $nights = [];
        for ($k = 56; $k >= 1; $k--) {
            $D = $today->modify("-$k days");
            $eve = $D->setTime(18, 0)->getTimestamp(); $late = $D->modify('+1 day')->setTime(3, 0)->getTimestamp();
            $bed = null;
            foreach ($closed as $s) {
                if ($s['start'] < $eve || $s['start'] >= $late) continue;
                if ($sleepIn($s['start'], $s['start'] + 6 * 3600) >= 180) { $bed = $s['start']; break; }
            }
            if ($bed === null) continue;
            $mornEnd = $D->modify('+1 day')->setTime(8, 0)->getTimestamp();
            $wMin = $D->modify('+1 day')->setTime(4, 0)->getTimestamp(); $wMax = $D->modify('+1 day')->setTime(12, 0)->getTimestamp();
            $wake = null;
            foreach ($closed as $s) if ($s['start'] >= $bed && $s['start'] < $mornEnd && $s['stop'] >= $wMin && $s['stop'] <= $wMax) $wake = max($wake ?? 0, $s['stop']);
            $noon = $D->setTime(12, 0)->getTimestamp(); $mid = $D->modify('+1 day')->setTime(0, 0)->getTimestamp();
            $nights[] = [
                'night' => $D->format('Y-m-d'),
                'bed' => date('H:i', $bed), 'bedMin' => intdiv($bed - $noon, 60),            // minuty od 12:00 dnia D (20:30 → 510)
                'wake' => $wake ? date('H:i', $wake) : null, 'wakeMin' => $wake ? intdiv($wake - $mid, 60) : null,   // minuty od północy
                'nightMin' => $wake ? intdiv($wake - $bed, 60) : null,
                'sleepMin' => $wake ? $sleepIn($bed, $wake) : null,
            ];
        }
        $stat = static function (array $vals): ?array {
            $vals = array_values(array_filter($vals, static fn($v) => $v !== null));
            $n = count($vals); if ($n < 2) return $n ? ['avg' => (int)round($vals[0]), 'sd' => null, 'n' => 1] : null;
            $avg = array_sum($vals) / $n; $var = 0.0; foreach ($vals as $v) $var += ($v - $avg) ** 2;
            return ['avg' => (int)round($avg), 'sd' => (int)round(sqrt($var / ($n - 1))), 'n' => $n];
        };
        $win = static function (int $fromK, int $toK) use ($nights, $today, $stat) {
            $a = $today->modify("-$fromK days")->format('Y-m-d'); $b = $today->modify("-$toK days")->format('Y-m-d');
            $sel = array_values(array_filter($nights, static fn($n) => strcmp($n['night'], $a) >= 0 && strcmp($n['night'], $b) <= 0));
            return ['bed' => $stat(array_column($sel, 'bedMin')), 'wake' => $stat(array_column($sel, 'wakeMin')),
                    'night' => $stat(array_column($sel, 'nightMin')), 'from' => $a, 'to' => $b];
        };
        return ['nights' => $nights, 'last7' => $win(7, 1), 'prev7' => $win(14, 8), 'last28' => $win(28, 1)];
    }
    public static function clockFromBed(int $m): string { $t = (720 + $m) % 1440; return sprintf('%d:%02d', intdiv($t, 60), $t % 60); }
    public static function clockFromMid(int $m): string { $t = (($m % 1440) + 1440) % 1440; return sprintf('%d:%02d', intdiv($t, 60), $t % 60); }

    /* ------------------------------ co się zmieniło ----------------------------- */
    public static function weekChanges(array $entries, DateTimeImmutable $now, DateTimeImmutable $yest, array $rhythm, array $milk): array
    {
        $span = static fn(int $a, int $b) => [$yest->modify("-$a days")->format('Y-m-d'), $yest->modify("-$b days")->format('Y-m-d')];
        $cur = Report::build($entries, 'day', '', $now, null, $span(6, 0));
        $prv = Report::build($entries, 'day', '', $now, null, $span(13, 7));
        $m = static function (array $d): array {
            $t = $d['totals']; $ad = max(1, $t['activeDays']);
            return [
                'active' => $t['activeDays'],
                'feeds' => $t['avg']['feeds'], 'meals' => $t['avg']['meals'], 'milkMl' => $t['avg']['milkMl'],
                'breast' => ($t['breastL'] + $t['breastR']) / $ad,
                'wet' => $t['avg']['wet'], 'dirty' => $t['avg']['dirty'],
                'sleep' => $t['avg']['sleep'], 'sleepNight' => $t['avg']['sleepNight'], 'sleepDay' => $t['avg']['sleepDay'],
                'naps' => $t['avg']['naps'], 'nightMeals' => $t['nightMeals'] / $ad,
                'gap' => $t['gapAvg'], 'longest' => $t['longSleep']['min'] ?? null,
            ];
        };
        $c = $m($cur); $p = $m($prv);
        $r = $rhythm;
        $mk = $milk['days'];
        $mlkgAvg = static function (array $rows) { $v = array_values(array_filter(array_column($rows, 'mlKg'), static fn($x) => $x !== null)); return $v ? array_sum($v) / count($v) : null; };
        $curFrom = $cur['from']; $prvFrom = $prv['from'];
        $mlkgCur = $mlkgAvg(array_filter($mk, static fn($x) => strcmp($x['date'], $curFrom) >= 0));
        $mlkgPrv = $mlkgAvg(array_filter($mk, static fn($x) => strcmp($x['date'], $prvFrom) >= 0 && strcmp($x['date'], $curFrom) < 0));
        // [klucz, etykieta, obecnie, poprzednio, rodzaj: min | ml | num | clockBed | clockWake | mlkg, miejsca po przecinku]
        $rows = [
            ['sleep', 'Sen łącznie na dobę', $c['sleep'], $p['sleep'], 'min', 0],
            ['sleepNight', 'Sen nocą (21–7)', $c['sleepNight'], $p['sleepNight'], 'min', 0],
            ['sleepDay', 'Sen w dzień', $c['sleepDay'], $p['sleepDay'], 'min', 0],
            ['longest', 'Najdłuższy sen w tygodniu', $c['longest'], $p['longest'], 'min', 0],
            ['bed', 'Zaśnięcie na noc (średnio)', $r['last7']['bed']['avg'] ?? null, $r['prev7']['bed']['avg'] ?? null, 'clockBed', 0],
            ['wake', 'Pobudka rano (średnio)', $r['last7']['wake']['avg'] ?? null, $r['prev7']['wake']['avg'] ?? null, 'clockWake', 0],
            ['naps', 'Drzemki na dzień', $c['naps'], $p['naps'], 'num', 1],
            ['feeds', 'Karmienia na dzień', $c['feeds'], $p['feeds'], 'num', 1],
            ['gap', 'Średnia przerwa między posiłkami', $c['gap'], $p['gap'], 'min', 0],
            ['nightMeals', 'Posiłki nocą (21–7) na dobę', $c['nightMeals'], $p['nightMeals'], 'num', 1],
            ['milkMl', 'Mleko z butelki na dzień', $c['milkMl'], $p['milkMl'], 'ml', 0],
            ['mlkg', 'Mleko z butelki na kg wagi', $mlkgCur, $mlkgPrv, 'mlkg', 0],
            ['breast', 'Pierś (minuty) na dzień', $c['breast'], $p['breast'], 'min', 0],
            ['wet', 'Mokre pieluchy na dzień', $c['wet'], $p['wet'], 'num', 1],
            ['dirty', 'Brudne pieluchy na dzień', $c['dirty'], $p['dirty'], 'num', 1],
        ];
        $out = [];
        foreach ($rows as [$k, $label, $a, $b, $kind, $dec]) {
            if ($c['active'] === 0) $a = null;
            if ($p['active'] === 0) $b = null;
            if ($a === null && $b === null) continue;
            $out[] = ['key' => $k, 'label' => $label, 'cur' => $a === null ? null : round((float)$a, 2), 'prev' => $b === null ? null : round((float)$b, 2), 'kind' => $kind, 'dec' => $dec];
        }
        return ['cur' => ['from' => $cur['from'], 'to' => $cur['to'], 'active' => $c['active']], 'prev' => ['from' => $prv['from'], 'to' => $prv['to'], 'active' => $p['active']], 'rows' => $out];
    }

    /** Wiersze „Co się zmieniło” jako tekst (do maila): [etykieta, wartość teraz, zmiana]. */
    public static function weekLines(array $week): array
    {
        $fmt = static function (?float $v, string $kind, int $dec): string {
            if ($v === null) return '—';
            return match ($kind) {
                'min' => Report::fmtMin((int)round($v)),
                'ml' => Report::fmtNum($v) . ' ml',
                'mlkg' => Report::fmtNum($v) . ' ml/kg',
                'clockBed' => self::clockFromBed((int)round($v)),
                'clockWake' => self::clockFromMid((int)round($v)),
                default => Report::fmtNum($v, $dec),
            };
        };
        $lines = [];
        foreach ($week['rows'] as $r) {
            $delta = '';
            if ($r['cur'] !== null && $r['prev'] !== null) {
                $d = $r['cur'] - $r['prev'];
                $sign = $d > 0 ? '+' : ($d < 0 ? '−' : '±');
                $abs = abs($d);
                $delta = match ($r['kind']) {
                    'min', 'clockBed', 'clockWake' => (round($abs) < 1 ? 'bez zmian' : $sign . Report::fmtMin((int)round($abs)) . ($r['kind'] === 'clockBed' || $r['kind'] === 'clockWake' ? ($d > 0 ? ' później' : ' wcześniej') : '')),
                    'ml' => round($abs) < 1 ? 'bez zmian' : $sign . Report::fmtNum($abs) . ' ml',
                    'mlkg' => round($abs) < 1 ? 'bez zmian' : $sign . Report::fmtNum($abs) . ' ml/kg',
                    default => round($abs, $r['dec']) == 0 ? 'bez zmian' : $sign . Report::fmtNum($abs, $r['dec']),
                };
                if (in_array($r['kind'], ['clockBed', 'clockWake'], true) && round($abs) >= 1) $delta = Report::fmtMin((int)round($abs)) . ($d > 0 ? ' później' : ' wcześniej');
            } elseif ($r['cur'] !== null) $delta = 'brak danych z poprzedniego tygodnia';
            $lines[] = [$r['label'], $fmt($r['cur'], $r['kind'], $r['dec']), $delta];
        }
        return $lines;
    }
}
