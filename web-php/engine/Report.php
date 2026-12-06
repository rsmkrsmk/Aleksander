<?php
/* ============================================================================
   RAPORTY PDF (od 5.6.0)
   Report::build()  — zbiera WSZYSTKIE zapisane dane z wybranego okresu
                      (dzień, tydzień pn–nd, miesiąc, cały okres zapisu).
   Report::pdf()    — składa z nich plik PDF (biblioteka tFPDF w lib/tfpdf,
                      czcionki strony: Manrope i Sora, z polskimi znakami).
   Wywołanie: GET /api/report?range=day|week|month|all&date=RRRR-MM-DD
   ============================================================================ */
declare(strict_types=1);

final class Report
{
    const RANGES = ['day', 'week', 'month', 'all'];
    const MEAL_MERGE_MIN = 10;     // karmienie i butelka w odstępie do 10 min = jeden posiłek
    const MAX_GAP_MIN = 24 * 60;   // dłuższe „przerwy” to dziury w zapisie, nie przerwy w karmieniu

    const MONTHS_GEN = ['', 'stycznia', 'lutego', 'marca', 'kwietnia', 'maja', 'czerwca', 'lipca', 'sierpnia', 'września', 'października', 'listopada', 'grudnia'];
    const MONTHS_NOM = ['', 'styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
    const WEEKDAYS = ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'];
    const WD_SHORT = ['nd', 'pn', 'wt', 'śr', 'cz', 'pt', 'sb'];
    const MILK_NAMES = ['MLEKO_MATKI' => 'mleko matki', 'MLEKO_MODYFIKOWANE' => 'mleko modyfikowane', 'MLEKO_MIESZANE' => 'mleko mieszane', 'MLEKO' => 'mleko'];

    public static function childName(): string
    {
        if (method_exists('Config', 'childName')) { $n = (string)Config::childName(); return $n !== '' ? $n : 'Maluszek'; }
        return 'Aleksander';
    }
    public static function brand(): string { return defined('REPORT_BRAND') ? (string)REPORT_BRAND : 'Leśny Dziennik'; }

    /* ------------------------------- okres ---------------------------------- */
    /** [from, to (włącznie), partial] jako DateTimeImmutable (północ). */
    public static function period(string $range, string $date, array $entries, DateTimeImmutable $now): array
    {
        $today = $now->setTime(0, 0, 0);
        $d = null;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $d = $now->setDate((int)$m[1], (int)$m[2], (int)$m[3])->setTime(0, 0, 0);
        }
        if ($d === null || $d > $today) $d = $today;
        switch ($range) {
            case 'week':
                $from = $d->modify('-' . (((int)$d->format('N')) - 1) . ' days');
                $to = $from->modify('+6 days');
                break;
            case 'month':
                $from = $d->modify('first day of this month');
                $to = $d->modify('last day of this month');
                break;
            case 'all':
                $first = null;
                foreach ($entries as $e) if ($first === null || strcmp($e['date'], $first) < 0) $first = $e['date'];
                $from = $first !== null ? self::isoDate($first, $now) : $today;
                if ($from > $today) $from = $today;
                $to = $today;
                break;
            default:
                $from = $to = $d;
        }
        $partial = $to >= $today;
        if ($to > $today) $to = $today;
        return [$from, $to, $partial];
    }

    private static function isoDate(string $iso, DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->setDate((int)substr($iso, 0, 4), (int)substr($iso, 5, 2), (int)substr($iso, 8, 2))->setTime(0, 0, 0);
    }

    /* ------------------------------ formaty --------------------------------- */
    public static function fmtDateLong(DateTimeImmutable $d): string
    {
        return (int)$d->format('j') . ' ' . self::MONTHS_GEN[(int)$d->format('n')] . ' ' . $d->format('Y');
    }
    /** 14–20 września 2026 · 30 listopada – 5 grudnia 2026 · 28 grudnia 2026 – 3 stycznia 2027 */
    public static function fmtRange(DateTimeImmutable $a, DateTimeImmutable $b): string
    {
        if ($a->format('Y-m-d') === $b->format('Y-m-d')) return self::fmtDateLong($a);
        if ($a->format('Y-m') === $b->format('Y-m')) return (int)$a->format('j') . '–' . self::fmtDateLong($b);
        if ($a->format('Y') === $b->format('Y')) return (int)$a->format('j') . ' ' . self::MONTHS_GEN[(int)$a->format('n')] . ' – ' . self::fmtDateLong($b);
        return self::fmtDateLong($a) . ' – ' . self::fmtDateLong($b);
    }
    public static function fmtDateShort(string $iso): string { return (int)substr($iso, 8, 2) . '.' . substr($iso, 5, 2); }
    public static function fmtDatePl(string $iso): string { return substr($iso, 8, 2) . '.' . substr($iso, 5, 2) . '.' . substr($iso, 0, 4); }
    public static function fmtMin(int $m): string
    {
        if ($m < 60) return $m . ' min';
        return intdiv($m, 60) . ' h ' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT) . ' min';
    }
    public static function fmtH(int $m): string
    {
        return intdiv($m, 60) . ':' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT);
    }
    public static function fmtNum(float $n, int $dec = 0): string { return number_format($n, $dec, ',', ' '); }
    /** 1 butelka, 2 butelki, 5 butelek (z liczbą). */
    public static function plural(int $n, string $one, string $few, string $many): string
    {
        $w = $n === 1 ? $one : (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14)) ? $few : $many);
        return $n . ' ' . $w;
    }
    public static function fmtG(int $g): string { return self::fmtNum($g) . ' g'; }
    private static function ageText(int $days): string
    {
        if ($days < 0) return '';
        $w = intdiv($days, 7); $r = $days % 7;
        return $days . '. dzień życia (' . $w . ' tyg.' . ($r ? ' ' . $r . ' dni' : '') . ')';
    }

    /* ------------------------------- dane ----------------------------------- */
    /**
     * Zbiera dane okresu. $nights: funkcja zwracająca analizy nocy z kamery (SleepStats::analyses)
     * albo null — wtedy raport nie ma sekcji nocy.
     */
    public static function build(array $entries, string $range, string $date, DateTimeImmutable $now, ?callable $nights = null, ?array $span = null): array
    {
        if (!in_array($range, self::RANGES, true)) $range = 'day';
        [$from, $to, $partial] = self::period($range, $date, $entries, $now);
        // 5.8.0: dowolny zakres [od, do] (porównania tygodni, rytm, ml/kg) — zamiast okresu kalendarzowego
        if ($span !== null) {
            $from = $now->setDate((int)substr($span[0], 0, 4), (int)substr($span[0], 5, 2), (int)substr($span[0], 8, 2))->setTime(0, 0, 0);
            $to = $now->setDate((int)substr($span[1], 0, 4), (int)substr($span[1], 5, 2), (int)substr($span[1], 8, 2))->setTime(0, 0, 0);
            if ($to < $from) [$from, $to] = [$to, $from];
            $partial = $to >= $now->setTime(0, 0, 0);
        }
        $fromIso = $from->format('Y-m-d'); $toIso = $to->format('Y-m-d');
        $nowTs = $now->getTimestamp();

        // wpisy z czasem, posortowane chronologicznie (plik może mieć wpisy dopisane wstecz)
        $all = [];
        foreach (array_values($entries) as $i => $e) {
            $ts = Domain::csvDateTimeToDate($e['date'], $e['time']);
            if ($ts === null) continue;
            $e['ts'] = $ts->getTimestamp(); $e['_i'] = $i;
            $all[] = $e;
        }
        usort($all, static fn($a, $b) => $a['ts'] <=> $b['ts'] ?: $a['_i'] <=> $b['_i']);

        // dni okresu
        $days = [];
        for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
            $iso = $d->format('Y-m-d');
            $days[$iso] = [
                'date' => $iso, 'dow' => (int)$d->format('w'), 'dol' => Domain::dayOfLifeForDate($iso),
                'feeds' => 0, 'breastL' => 0, 'breastR' => 0, 'bottles' => 0, 'milkMl' => 0,
                'milkByType' => array_fill_keys(array_keys(self::MILK_NAMES), 0),
                'wet' => 0, 'dirty' => 0, 'pumpCount' => 0, 'pumpMl' => 0, 'vitD' => 0, 'baths' => 0,
                'weights' => [], 'sleepDay' => 0, 'sleepNight' => 0, 'naps' => 0, 'entries' => 0,
                'meals' => 0, 'nightMeals' => 0,
            ];
        }
        $inPeriod = static fn(string $iso) => strcmp($iso, $fromIso) >= 0 && strcmp($iso, $toIso) <= 0;

        // --- sen: sesje START->STOP (1..840 min), jak na stronie i urządzeniu ---
        $sessions = []; $open = null; $orphanStop = 0; $lostStart = 0; $tooLong = 0;
        foreach ($all as $e) {
            if ($e['type'] === 'SEN_START') {
                if ($open !== null) $lostStart++;
                $open = $e;
            } elseif ($e['type'] === 'SEN_STOP') {
                if ($open === null) { $orphanStop++; continue; }
                $min = intdiv($e['ts'] - $open['ts'], 60);
                if ($min >= 1 && $min <= Config::SLEEP_MAX_SESSION_MIN) $sessions[] = ['start' => $open['ts'], 'stop' => $e['ts'], 'min' => $min, 'open' => false];
                elseif ($min > Config::SLEEP_MAX_SESSION_MIN) $tooLong++;
                $open = null;
            }
        }
        if ($open !== null && $open['ts'] <= $nowTs) {
            $min = intdiv($nowTs - $open['ts'], 60);
            if ($min >= 1 && $min <= Config::SLEEP_MAX_SESSION_MIN) $sessions[] = ['start' => $open['ts'], 'stop' => $nowTs, 'min' => $min, 'open' => true];
        }
        $isNight = static fn(int $ts) => ((int)date('G', $ts) >= Config::SLEEP_NIGHT_START_HOUR || (int)date('G', $ts) < Config::SLEEP_NIGHT_END_HOUR);
        $perSessions = [];
        foreach ($sessions as $s) {
            $cur = $s['start']; $inside = 0; $guard = 0;
            while ($cur < $s['stop'] && $guard++ < 2000) {
                // do najbliższej pełnej godziny (jak Domain::accrueSleepInterval)
                $mm = (int)date('i', $cur); $ss = (int)date('s', $cur);
                $next = min($s['stop'], $cur + 3600 - ($mm * 60 + $ss));
                $seg = intdiv($next - $cur, 60);
                $iso = date('Y-m-d', $cur);
                if ($seg > 0 && isset($days[$iso])) {
                    if ($isNight($cur)) $days[$iso]['sleepNight'] += $seg; else $days[$iso]['sleepDay'] += $seg;
                    $inside += $seg;
                }
                $cur = $next;
            }
            $sIso = date('Y-m-d', $s['start']);
            if (isset($days[$sIso]) && !$isNight($s['start'])) $days[$sIso]['naps']++;
            if ($inside > 0 || isset($days[$sIso])) $perSessions[] = $s + ['night' => $isNight($s['start'])];
        }

        // --- posiłki (karmienie + butelka w odstępie do 10 min = jeden) i przerwy ---
        $meals = [];
        foreach ($all as $e) {
            if ($e['type'] !== 'KARMIENIE' && !Domain::isMilkType($e['type'])) continue;
            if ($e['ts'] > $nowTs) continue;
            $n = count($meals);
            if ($n && $e['ts'] - $meals[$n - 1] <= self::MEAL_MERGE_MIN * 60) continue;
            $meals[] = $e['ts'];
        }
        $gaps = [];
        foreach ($meals as $k => $ts) {
            $iso = date('Y-m-d', $ts);
            if (!isset($days[$iso])) continue;
            $days[$iso]['meals']++;
            if ($isNight($ts)) $days[$iso]['nightMeals']++;
            if ($k > 0) {
                $g = intdiv($ts - $meals[$k - 1], 60);
                if ($g > 0 && $g <= self::MAX_GAP_MIN) $gaps[] = ['min' => $g, 'from' => $meals[$k - 1], 'to' => $ts];
            }
        }

        // --- wpisy okresu: liczniki, dziennik ---
        $log = []; $weights = []; $prevWeight = null; $bathTimes = []; $pumps = []; $bottleList = [];
        $sessionByStop = [];
        foreach ($sessions as $s) if (!$s['open']) $sessionByStop[$s['stop']] = $s['min'];
        foreach ($all as $e) {
            if ($e['type'] === 'WAGA' && $e['ml'] > 0 && !$inPeriod($e['date'])) { if (strcmp($e['date'], $fromIso) < 0) $prevWeight = $e; continue; }
            if (!$inPeriod($e['date'])) continue;
            $x = &$days[$e['date']];
            $x['entries']++;
            $t = $e['type'];
            $label = $t; $detail = '';
            if ($t === 'KARMIENIE') {
                $x['feeds']++; $x['breastL'] += max(0, $e['piersLeft']); $x['breastR'] += max(0, $e['piersRight']);
                $label = 'Karmienie';
                $detail = ($e['piersLeft'] > 0 || $e['piersRight'] > 0) ? 'pierś lewa ' . $e['piersLeft'] . ' min · prawa ' . $e['piersRight'] . ' min' : '';
            } elseif (Domain::isMilkType($t)) {
                $x['bottles']++; $x['milkMl'] += $e['ml']; $x['milkByType'][$t] += $e['ml'];
                $label = 'Butelka'; $detail = $e['ml'] . ' ml · ' . self::MILK_NAMES[$t];
                $bottleList[] = $e['ml'];
            } elseif ($t === 'PIELUCHA_MOKRA') { $x['wet']++; $label = 'Pielucha'; $detail = 'mokra'; }
            elseif ($t === 'PIELUCHA_BRUDNA') { $x['dirty']++; $label = 'Pielucha'; $detail = 'brudna'; }
            elseif ($t === 'ODCIAGANIE') { $x['pumpCount']++; $x['pumpMl'] += $e['ml']; $label = 'Odciąganie'; $detail = $e['ml'] > 0 ? $e['ml'] . ' ml' : ''; $pumps[] = $e; }
            elseif ($t === 'WITAMINA_D') { $x['vitD']++; $label = 'Witamina D'; }
            elseif ($t === 'KAPIEL') { $x['baths']++; $label = 'Kąpiel'; $bathTimes[] = $e; }
            elseif ($t === 'WAGA') {
                $x['weights'][] = (int)$e['ml']; $label = 'Waga'; $detail = self::fmtG((int)$e['ml']);
                if ($e['ml'] > 0) {
                    $diff = $prevWeight !== null ? (int)$e['ml'] - (int)$prevWeight['ml'] : null;
                    $dd = $prevWeight !== null ? max(0, intdiv($e['ts'] - $prevWeight['ts'] + 43200, 86400)) : null;
                    $weights[] = ['date' => $e['date'], 'time' => $e['time'], 'g' => (int)$e['ml'], 'dol' => Domain::dayOfLifeForDate($e['date']),
                                  'diff' => $diff, 'days' => $dd, 'perDay' => ($diff !== null && $dd) ? $diff / $dd : null];
                    $prevWeight = $e;
                    if ($diff !== null) $detail .= ' (' . ($diff >= 0 ? '+' : '−') . abs($diff) . ' g)';
                }
            }
            elseif ($t === 'SEN_START') { $label = 'Zasnął'; }
            elseif ($t === 'SEN_STOP') { $label = 'Obudził się'; if (isset($sessionByStop[$e['ts']])) $detail = 'sen ' . self::fmtMin($sessionByStop[$e['ts']]); }
            unset($x);
            $log[] = ['date' => $e['date'], 'time' => $e['time'], 'type' => $t, 'label' => $label, 'detail' => $detail, 'future' => $e['ts'] > $nowTs];
        }

        // --- sumy okresu ---
        $sum = static fn(string $k) => array_sum(array_column($days, $k));
        $nDays = count($days);
        $activeDays = count(array_filter($days, static fn($d) => $d['entries'] > 0));
        $milkByType = array_fill_keys(array_keys(self::MILK_NAMES), 0);
        foreach ($days as $d) foreach ($d['milkByType'] as $k => $v) $milkByType[$k] += $v;
        $gapMins = array_column($gaps, 'min');
        $longGap = null; foreach ($gaps as $g) if ($longGap === null || $g['min'] > $longGap['min']) $longGap = $g;
        $longSleep = null;
        foreach ($perSessions as $s) {
            if (!isset($days[date('Y-m-d', $s['start'])]) && !isset($days[date('Y-m-d', $s['stop'])])) continue;
            if ($longSleep === null || $s['min'] > $longSleep['min']) $longSleep = $s;
        }
        $totals = [
            'days' => $nDays, 'activeDays' => $activeDays, 'entries' => count($log),
            'feeds' => $sum('feeds'), 'breastL' => $sum('breastL'), 'breastR' => $sum('breastR'),
            'bottles' => $sum('bottles'), 'milkMl' => $sum('milkMl'), 'milkByType' => $milkByType,
            'avgBottle' => $bottleList ? (int)round(array_sum($bottleList) / count($bottleList)) : 0,
            'wet' => $sum('wet'), 'dirty' => $sum('dirty'), 'pumpCount' => $sum('pumpCount'), 'pumpMl' => $sum('pumpMl'),
            'vitD' => $sum('vitD'), 'baths' => $sum('baths'),
            'sleepDay' => $sum('sleepDay'), 'sleepNight' => $sum('sleepNight'), 'naps' => $sum('naps'),
            'meals' => $sum('meals'), 'nightMeals' => $sum('nightMeals'),
            'gapAvg' => $gapMins ? (int)round(array_sum($gapMins) / count($gapMins)) : null,
            'gapMax' => $longGap, 'gapMin' => $gapMins ? min($gapMins) : null, 'gapCount' => count($gapMins),
            'longSleep' => $longSleep, 'sleepSessions' => count($perSessions),
            'sleepIssues' => ['orphanStop' => $orphanStop, 'lostStart' => $lostStart, 'tooLong' => $tooLong],
        ];
        // średnie liczone na dni z wpisami (dzień bez wpisów to zwykle brak zapisu, nie brak karmień)
        $div = max(1, $activeDays);
        $avg = static fn($v) => $v / $div;
        $totals['avg'] = [
            'feeds' => $avg($totals['feeds']), 'milkMl' => $avg($totals['milkMl']), 'wet' => $avg($totals['wet']),
            'dirty' => $avg($totals['dirty']), 'sleep' => $avg($totals['sleepDay'] + $totals['sleepNight']),
            'sleepDay' => $avg($totals['sleepDay']), 'sleepNight' => $avg($totals['sleepNight']), 'naps' => $avg($totals['naps']),
            'meals' => $avg($totals['meals']),
        ];

        // waga: trend okresu i norma wg wieku
        $wTrend = null;
        if (count($weights) >= 2) {
            $a = $weights[0]; $b = $weights[count($weights) - 1];
            $dd = Domain::dayOfLifeForDate($b['date']) - Domain::dayOfLifeForDate($a['date']);
            if ($dd >= 2) $wTrend = ['from' => $a, 'to' => $b, 'diff' => $b['g'] - $a['g'], 'perDay' => ($b['g'] - $a['g']) / $dd, 'days' => $dd];
        }
        $lastDol = Domain::dayOfLifeForDate($toIso);

        // noce z kamery (data nocy = wieczór; raport dzienny pokazuje też noc poprzedzającą ten dzień)
        $nightRows = [];
        if ($nights !== null) {
            try {
                $nFrom = $range === 'day' ? $from->modify('-1 day')->format('Y-m-d') : $fromIso;
                foreach ((array)$nights() as $night => $a) {
                    if (strcmp((string)$night, $nFrom) < 0 || strcmp((string)$night, $toIso) > 0) continue;
                    $br = SleepStats::brief($a);
                    $nightRows[] = $br + ['coveragePct' => $a['metrics']['coveragePct'] ?? null, 'motionMin' => $a['metrics']['motionMin'] ?? null];
                }
            } catch (Throwable $e) {
                error_log('Report nights: ' . $e->getMessage());
            }
        }

        // podsumowanie miesięcy (cały okres) i tygodni (miesiąc, cały okres)
        $group = static function (array $days, callable $key) {
            $g = [];
            foreach ($days as $d) {
                $k = $key($d);
                if (!isset($g[$k])) $g[$k] = ['key' => $k, 'from' => $d['date'], 'to' => $d['date'], 'days' => 0, 'active' => 0,
                    'feeds' => 0, 'milkMl' => 0, 'wet' => 0, 'dirty' => 0, 'sleep' => 0, 'naps' => 0, 'baths' => 0, 'pumpMl' => 0, 'weights' => []];
                $x = &$g[$k];
                $x['to'] = $d['date']; $x['days']++; if ($d['entries'] > 0) $x['active']++;
                foreach (['feeds', 'milkMl', 'wet', 'dirty', 'naps', 'baths', 'pumpMl'] as $f) $x[$f] += $d[$f];
                $x['sleep'] += $d['sleepDay'] + $d['sleepNight'];
                foreach ($d['weights'] as $w) $x['weights'][] = $w;
                unset($x);
            }
            return array_values($g);
        };
        $weeks = $group($days, static fn($d) => date('o-W', strtotime($d['date'] . ' 12:00')));
        $months = $group($days, static fn($d) => substr($d['date'], 0, 7));

        // nagłówek
        $titles = ['day' => 'Raport dzienny', 'week' => 'Raport tygodniowy', 'month' => 'Raport miesięczny', 'all' => 'Raport z całego okresu'];
        if ($range === 'day') $sub = mb_convert_case(self::WEEKDAYS[(int)$from->format('w')], MB_CASE_TITLE, 'UTF-8') . ', ' . self::fmtDateLong($from);
        elseif ($range === 'month') $sub = mb_convert_case(self::MONTHS_NOM[(int)$from->format('n')], MB_CASE_TITLE, 'UTF-8') . ' ' . $from->format('Y');
        else $sub = self::fmtRange($from, $to);
        $dolFrom = Domain::dayOfLifeForDate($fromIso);
        $ageLine = $range === 'day' ? self::ageText($dolFrom) : ($dolFrom >= 0 ? 'Dni życia ' . $dolFrom . '–' . $lastDol : '');

        return [
            'range' => $range, 'from' => $fromIso, 'to' => $toIso, 'partial' => $partial,
            'title' => $titles[$range], 'subtitle' => $sub, 'ageLine' => $ageLine,
            'generated' => $now->format('d.m.Y H:i'), 'nowTs' => $nowTs,
            'child' => self::childName(), 'brand' => self::brand(),
            'days' => array_values($days), 'totals' => $totals, 'log' => $log,
            'sessions' => $perSessions, 'gaps' => $gaps, 'weights' => $weights, 'weightTrend' => $wTrend,
            'weightBand' => Domain::gainBandPerDay($lastDol), 'birthWeight' => Config::BIRTH_WEIGHT_G,
            'sleepNeed' => Domain::sleepNeedMinutes(max(0, $lastDol)), 'napTarget' => Domain::napTargetCount(max(0, $lastDol)),
            'baths' => $bathTimes, 'pumps' => $pumps, 'nights' => $nightRows,
            'weeks' => $weeks, 'months' => $months,
        ];
    }

    public static function fileName(array $d): string
    {
        $n = ['day' => 'dzien', 'week' => 'tydzien', 'month' => 'miesiac', 'all' => 'caly-okres'][$d['range']];
        $p = $d['range'] === 'day' ? $d['from'] : ($d['range'] === 'month' ? substr($d['from'], 0, 7) : $d['from'] . '_' . $d['to']);
        return 'raport-' . $n . '-' . $p . '.pdf';
    }

    /** Krótki opis do zakładki Raporty (bez nocy z kamery, bez PDF). */
    public static function info(array $d): array
    {
        return ['range' => $d['range'], 'from' => $d['from'], 'to' => $d['to'], 'title' => $d['title'], 'subtitle' => $d['subtitle'],
                'days' => $d['totals']['days'], 'activeDays' => $d['totals']['activeDays'], 'entries' => $d['totals']['entries'],
                'partial' => $d['partial'], 'file' => self::fileName($d)];
    }

    /* ---------------- seria okresów (5.6.1): zakres od–do, raport za raportem ---------------- */
    const SERIES_MAX = ['day' => 200, 'week' => 60, 'month' => 36];
    const SERIES_TITLE = ['day' => 'Raporty dzienne', 'week' => 'Raporty tygodniowe', 'month' => 'Raporty miesięczne'];

    /** Daty kotwic kolejnych okresów (dni / tygodnie pn–nd / miesiące) obejmujących zakres od–do. */
    public static function seriesAnchors(string $range, string $fromS, string $toS, DateTimeImmutable $now, ?string $first = null, bool $unlimited = false): array
    {
        if (!isset(self::SERIES_MAX[$range])) throw new InvalidArgumentException('Zakres dat działa dla dni, tygodni i miesięcy.');
        $today = $now->setTime(0, 0, 0);
        $parse = static function (string $v) use ($now) {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
            return $now->setDate((int)$m[1], (int)$m[2], (int)$m[3])->setTime(0, 0, 0);
        };
        $a = $parse($fromS); $b = $parse($toS);
        if ($a === null || $b === null) throw new InvalidArgumentException('Podaj obie daty: od i do.');
        if ($a > $b) [$a, $b] = [$b, $a];
        if ($b > $today) $b = $today;
        if ($a > $today) $a = $today;
        // przed pierwszym wpisem nie ma czego raportować: zakres zaczyna się od pierwszego wpisu
        if ($first !== null && ($fd = $parse($first)) !== null && $a < $fd) { $a = $fd > $b ? $b : $fd; }
        if ($range === 'week') $a = $a->modify('-' . (((int)$a->format('N')) - 1) . ' days');
        if ($range === 'month') $a = $a->modify('first day of this month');
        $step = ['day' => '+1 day', 'week' => '+7 days', 'month' => 'first day of next month'][$range];
        $out = [];
        for ($d = $a; $d <= $b; $d = $d->modify($step)) {
            $out[] = $d->format('Y-m-d');
            if (!$unlimited && count($out) > self::SERIES_MAX[$range]) {
                $w = ['day' => 'dni', 'week' => 'tygodni', 'month' => 'miesięcy'][$range];
                throw new InvalidArgumentException('Za długi zakres: najwyżej ' . self::SERIES_MAX[$range] . ' ' . $w . ' w jednym pliku.');
            }
        }
        return $out;
    }

    /** Opis serii bez liczenia raportów (dla zakładki). */
    public static function seriesInfo(array $entries, string $range, string $fromS, string $toS, DateTimeImmutable $now, bool $unlimited = false): array
    {
        $anchors = self::seriesAnchors($range, $fromS, $toS, $now, self::firstDate($entries), $unlimited);
        [$f] = self::period($range, $anchors[0], $entries, $now);
        [, $t, $partial] = self::period($range, $anchors[count($anchors) - 1], $entries, $now);
        $fi = $f->format('Y-m-d'); $ti = $t->format('Y-m-d'); $n = 0;
        foreach ($entries as $e) if (strcmp($e['date'], $fi) >= 0 && strcmp($e['date'], $ti) <= 0) $n++;
        return ['range' => $range, 'from' => $fi, 'to' => $ti, 'title' => self::SERIES_TITLE[$range], 'subtitle' => self::fmtRange($f, $t),
                'count' => count($anchors), 'days' => (int)$f->diff($t)->days + 1, 'entries' => $n, 'partial' => $partial,
                'file' => self::seriesFile($range, $fi, $ti)];
    }
    public static function firstDate(array $entries): ?string
    {
        $first = null;
        foreach ($entries as $e) if ($first === null || strcmp($e['date'], $first) < 0) $first = $e['date'];
        return $first;
    }
    private static function seriesFile(string $range, string $f, string $t): string
    {
        return 'raporty-' . ['day' => 'dzienne', 'week' => 'tygodniowe', 'month' => 'miesieczne'][$range] . '-' . $f . '_' . $t . '.pdf';
    }

    /** Dane wszystkich okresów serii (noce z kamery liczone raz). */
    public static function series(array $entries, string $range, string $fromS, string $toS, DateTimeImmutable $now, ?callable $nights = null, bool $unlimited = false): array
    {
        $info = self::seriesInfo($entries, $range, $fromS, $toS, $now, $unlimited);
        $memo = null;
        $nf = $nights === null ? null : static function () use (&$memo, $nights) { return $memo ??= $nights(); };
        $periods = [];
        foreach (self::seriesAnchors($range, $fromS, $toS, $now, self::firstDate($entries), $unlimited) as $a) $periods[] = self::build($entries, $range, $a, $now, $nf);
        return $info + ['periods' => $periods, 'brand' => self::brand(), 'child' => self::childName(), 'generated' => $now->format('d.m.Y H:i')];
    }

    public static function pdfSeries(array $s): string
    {
        if (!defined('FPDF_FONTPATH')) define('FPDF_FONTPATH', __DIR__ . '/lib/tfpdf/font/');
        require_once __DIR__ . '/lib/tfpdf/tfpdf.php';
        require_once __DIR__ . '/ReportPdf.php';
        // dwa przebiegi: pierwszy ustala strony początkowe okresów do spisu, drugi rysuje z numerami
        $p = new ReportPdf($s); $pages = $p->renderSeries($s, []);
        $p = new ReportPdf($s); $p->renderSeries($s, $pages);
        return $p->Output('S');
    }

    /* -------------------------------- PDF ----------------------------------- */
    public static function pdf(array $d): string
    {
        if (!defined('FPDF_FONTPATH')) define('FPDF_FONTPATH', __DIR__ . '/lib/tfpdf/font/');
        require_once __DIR__ . '/lib/tfpdf/tfpdf.php';
        require_once __DIR__ . '/ReportPdf.php';
        $p = new ReportPdf($d);
        $p->render();
        return $p->Output('S');
    }
}
