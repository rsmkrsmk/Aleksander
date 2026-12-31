<?php
/* ============================================================================
   ANALIZA NOCY Z KAMERY (jedna noc) — docs/PROJEKT_ANALIZA_NOCY.md, rozdział 5

   Wejście: plik nocy z serwera domowego (wersja 1 albo 2) + wpisy dziennika z okolicy tej nocy.
   Wyjście: położenia i zasypianie, okres snu, spokojne bloki, przebudzenia, rytm, kobierzec,
   zmiany pozycji, strefy, dźwięk, pogoda. Wszystkie progi w self::T (zmiana progu = nowa
   TUNE_VERSION = przeliczenie wszystkich nocy przy następnym odczycie).

   To ocena orientacyjna z ruchu i dźwięku, nie pomiar faz snu.
   ============================================================================ */
declare(strict_types=1);

final class SleepAnalysis
{
    const TUNE_VERSION = 5;   // 4 (5.12.0): NightCore; 5 (5.12.1): progi rodzica i polozenia dobrane na prawdziwych danych t620
    const T = [
        'activeC' => 4,          // minuta aktywna: >= 4 klatki z ruchem (z 120)
        'settleC' => 12,         // uspokojenie po powrocie do łóżeczka: jak w NightCore
        'peakSepMin' => 25,      // szczyty aktywności oddalone >= 25 min
        'rhythmR' => 0.25,       // minimalna siła rytmu (autokorelacja)
        'poseThr' => 6.0,        // zmiana pozycji: różnica obrazu spokojnych bloków >= 6 (0-255)
        'emptyRel' => 0.65, 'emptyDiff' => 5.0,   // puste łóżeczko: różnica od wzorca < 65% typowej dla tej nocy i o >= 5 mniejsza
        'diaryMatchMin' => 15,   // potwierdzenie dziennikiem: SEN_START w ±15 min
        'cryJoinS' => 180,       // płacz z przerwą do 3 min to jeden epizod
        'cryParentMin' => 20,    // rodzic do 20 min po początku płaczu = to on uspokoił
        'fixFrom' => 90, 'fixTo' => 690,   // stałe godziny do porównań nocy: 20:00-6:00 (minuty od 18:30)
    ];

    /** Wpisy dziennika jako [ts, type, ml] w zakresie [a, b], po czasie. Szacowane wpisy snu maja ml = 1.
     *  5.11.0: caly dziennik jest przeliczany i sortowany raz na zapytanie, a noc bierze z niego swoj wycinek. */
    public static function diaryRows(array $entries, int $a, int $b): array
    {
        static $src = null, $all = [];
        if ($src !== $entries) {
            $src = $entries; $all = [];
            foreach ($entries as $i => $e) {
                if (($e['auto'] ?? 0) === 2) continue;
                $ts = Domain::ts((string)($e['date'] ?? ''), (string)($e['time'] ?? ''));
                if ($ts === null) continue;
                $all[] = [$ts, (string)$e['type'], !empty($e['auto']) ? Config::SLEEP_AUTO_MARK : (int)($e['ml'] ?? 0), $i];
            }
            usort($all, static fn($x, $y) => $x[0] <=> $y[0] ?: $x[3] <=> $y[3]);
        }
        $lo = 0; $hi = count($all);
        while ($lo < $hi) { $m = ($lo + $hi) >> 1; if ($all[$m][0] < $a) $lo = $m + 1; else $hi = $m; }
        $out = [];
        for ($n = count($all); $lo < $n && $all[$lo][0] <= $b; $lo++) $out[] = array_slice($all[$lo], 0, 3);
        return $out;
    }

    /** Czy wiersz dziennika to sen dopisany automatycznie (szacunek). */
    public static function isAutoSleep(array $r): bool
    {
        return ($r[1] === 'SEN_START' || $r[1] === 'SEN_STOP') && (int)$r[2] === Config::SLEEP_AUTO_MARK;
    }

    public static function isFeed(string $type): bool
    {
        return $type === 'KARMIENIE' || strncmp($type, 'MLEKO', 5) === 0;
    }

    /** Pełna analiza jednej nocy. */
    public static function analyze(array $d, array $diary): array
    {
        $T = self::T;
        $v2 = isset($d['feat']['c']) && is_array($d['feat']['c']);
        $bin = (int)($d['bin_s'] ?? 5) ?: 5;
        if ($v2) {
            $ws = (int)$d['window']['start_ts']; $we = (int)$d['window']['end_ts'];
            $fc = array_map('intval', $d['feat']['c']);
            $per = intdiv(60, $bin); $n = intdiv(count($fc), $per);
            $c = [];
            for ($i = 0; $i < $n; $i++) {
                $sum = 0; $have = false;
                for ($k = $i * $per; $k < ($i + 1) * $per; $k++) if ($fc[$k] >= 0) { $sum += $fc[$k]; $have = true; }
                $c[] = $have ? $sum : -1;
            }
        } else {
            $ws = (int)round((float)($d['start_ts'] ?? 0)); $we = (int)round((float)($d['end_ts'] ?? 0));
            $c = array_map('intval', array_values((array)($d['timeline'] ?? [])));
            $n = count($c);
        }
        $at = static fn(int $i) => $ws + 60 * $i;
        $idx = static fn(int $ts) => (int)floor(($ts - $ws) / 60);

        $feeds = array_values(array_filter($diary, static fn($r) => self::isFeed($r[1])));
        // 5.11.0: potwierdza tylko „Zasnal” z przycisku; szacunek (karmienie + 60 min) nie
        $sleepStarts = array_values(array_filter($diary, static fn($r) => $r[1] === 'SEN_START' && !self::isAutoSleep($r)));

        // ---- 5.12.0: noc minuta po minucie (NightCore) z danymi t620, gdy są
        $pose = (array)($d['pose']['blocks'] ?? []);
        $emptyTs = self::emptyBlocks($pose);
        $parent = self::parentVisits($d);                      // null = t620 nie wysyła (starsze noce)
        $parMin = null;
        if ($parent !== null) { $parMin = []; foreach (array_unique(array_map('intval', $d['parent'])) as $t) { $i = $idx($t); if ($i >= 0) $parMin[$i] = ($parMin[$i] ?? 0) + 1; } }
        $posn = (array)($d['position'] ?? []);
        $clsM = array_map('intval', (array)($d['audio']['class_1min'] ?? []));
        $core = NightCore::run([
            'ws' => $ws, 'c' => $c, 'cls' => $clsM, 'feeds' => array_values(array_unique(array_map(static fn($r) => $r[0], $feeds))),
            'par' => $parMin, 'pos' => !empty($posn['present']) && is_string($posn['baby_1min'] ?? null) ? $posn['baby_1min'] : null,
            'empty' => array_map(static fn($b) => [$idx($b['start']), $idx($b['end'])], $emptyTs),
            'placed' => $v2 ? null : 0,                         // starsze noce (v1): tylko 22-6, dziecko już leży
        ]);
        if (!$core['parentOk']) $parent = null;

        // ---- położenia (wieczorne i powroty po wyjęciu), wyjęcia, poranna pobudka
        $placements = []; $removals = []; $out = []; $main = null;
        if ($core['placed'] !== null) {
            $main = ['placedAt' => $at($core['placed']), 'settledAt' => $core['settled'] !== null ? $at($core['settled']) : null,
                     'minutes' => $core['settled'] !== null ? $core['settled'] - $core['placed'] : null, 'status' => $core['status'],
                     'source' => $core['src'], 'confirmed' => false, 'kind' => 'wieczorne', 'afterFeedAt' => null];
            foreach ($sleepStarts as $r) if (abs($r[0] - $main['placedAt']) <= $T['diaryMatchMin'] * 60) $main['confirmed'] = true;
            if ($v2) $placements[] = $main; else $main = null;
        }
        foreach ($core['away'] as [$a, $b, $fm, $t6]) {
            $removals[] = ['at' => $at($a), 'kind' => 'karmienie'];
            $out[] = ['from' => $at($a), 'to' => $b !== null ? $at($b) : $we, 'back' => $b !== null, 'feedAt' => $fm !== null ? $at($fm) : null, 't620' => $t6];
            if ($b === null) continue;
            $set = null;                                        // uspokojenie po powrocie: 10 min z najwyżej 2 minutami ruchu
            for ($k = $b; $k + 10 <= $n && $k <= $b + 60 && $set === null; $k++) {
                $q = 0; for ($i = $k; $i < $k + 10; $i++) if ($c[$i] >= $T['settleC']) $q++;
                if ($q <= 2 && max(array_slice($c, $k, 10)) < 40) $set = $k;
            }
            $placements[] = ['placedAt' => $at($b), 'settledAt' => $set !== null ? $at($set) : null, 'minutes' => $set !== null ? $set - $b : null,
                             'status' => $set !== null ? 'ok' : 'niepewne', 'source' => 'wykryte', 'confirmed' => false, 'kind' => 'po-karmieniu', 'afterFeedAt' => $fm !== null ? $at($fm) : null];
        }
        if ($core['morning'] !== null) $removals[] = ['at' => $at($core['morning']), 'kind' => 'pobudka'];

        // ---- okres snu i stany minut: s spokojny, n niespokojny (sen), w czuwanie, o poza łóżeczkiem, z zasypianie, - brak danych
        $s0 = $core['sleepFrom'] ?? 0; $s1 = $core['sleepTo'] ?? $n; $state = $core['state'];
        $sleepStart = $at($s0); $sleepEnd = $at($s1);
        $cnt = static fn(string $ch, int $a = 0, ?int $b = null): int => $b !== null && $b <= $a ? 0 : substr_count(substr($state, $a, $b === null ? null : $b - $a), $ch);
        $quietTotal = $cnt('s'); $restless = $cnt('n'); $awake = $cnt('w');

        // ---- spokojne bloki
        $blockList = static function (int $a, int $b) use ($state, $at): array {
            $o = []; $run = null;
            for ($i = $a; $i <= $b; $i++) {
                if ($i < $b && $state[$i] === 's') { $run ??= $i; continue; }
                if ($run !== null) { $o[] = ['start' => $at($run), 'min' => $i - $run]; $run = null; }
            }
            return $o;
        };
        $blocks = $blockList($s0, $s1);
        $sorted = $blocks; usort($sorted, static fn($a, $b) => $b['min'] <=> $a['min']);
        $mid = (int)(($sleepStart + $sleepEnd) / 2);
        $half1 = 0; $half2 = 0;
        foreach ($blocks as $b) { if ($b['start'] < $mid) $half1 = max($half1, $b['min']); else $half2 = max($half2, $b['min']); }

        // ---- czuwanie: dziecko rusza się prawie bez przerwy (samo poruszanie się przez sen to nadal sen)
        $wakeList = array_map(static fn($w) => ['start' => $at($w[0]), 'min' => $w[1] - $w[0], 'activeMin' => $w[1] - $w[0], 'end' => $w[2], 'react' => $w[3]], $core['wakes']);
        // minuty poza łóżeczkiem nie liczą się do rytmu i kobierca
        for ($i = 0; $i < $n; $i++) if ($state[$i] === 'o' || ($core['morning'] !== null && $i >= $core['morning'])) $c[$i] = -1;

        // ---- rytm: aktywność co 5 min, szczyty, autokorelacja co 10 min
        $a5 = []; for ($i = 0; $i + 5 <= $n; $i += 5) { $s = 0; for ($k = $i; $k < $i + 5; $k++) $s += max(0, $c[$k]); $a5[] = $s; }
        $peaks = []; $from5 = intdiv($s0, 5); $to5 = intdiv($s1, 5);
        $sm = [];
        for ($i = 0; $i < count($a5); $i++) $sm[$i] = (($a5[$i - 1] ?? $a5[$i]) + 2 * $a5[$i] + ($a5[$i + 1] ?? $a5[$i])) / 4;
        $mxs = $sm ? max(array_slice($sm, $from5, max(1, $to5 - $from5)) ?: [0]) : 0;
        $thr = max(10, 0.25 * $mxs); $last = -1000;
        for ($i = max(1, $from5); $i < min(count($sm) - 1, $to5); $i++) {
            if ($sm[$i] >= $thr && $sm[$i] >= $sm[$i - 1] && $sm[$i] > $sm[$i + 1]) {
                if (($i - $last) * 5 >= $T['peakSepMin']) { $peaks[] = $i; $last = $i; }
                elseif ($sm[$i] > $sm[$last]) { $peaks[count($peaks) - 1] = $i; $last = $i; }
            }
        }
        $intervals = [];
        for ($k = 1; $k < count($peaks); $k++) { $iv = ($peaks[$k] - $peaks[$k - 1]) * 5; if ($iv >= 30 && $iv <= 120) $intervals[] = $iv; }
        sort($intervals);
        $a10 = []; for ($i = $s0; $i + 10 <= $s1; $i += 10) { $s = 0; for ($k = $i; $k < $i + 10; $k++) $s += max(0, $c[$k]); $a10[] = $s; }
        $bestLag = null; $bestR = 0.0;
        if (count($a10) >= 12) {
            $mu = array_sum($a10) / count($a10); $den = 0.0;
            foreach ($a10 as $x) $den += ($x - $mu) ** 2;
            if ($den > 0) for ($lag = 4; $lag <= 12 && $lag < count($a10) - 3; $lag++) {
                $num = 0.0; for ($i = 0; $i + $lag < count($a10); $i++) $num += ($a10[$i] - $mu) * ($a10[$i + $lag] - $mu);
                $r = $num / $den; if ($r > $bestR) { $bestR = $r; $bestLag = $lag; }
            }
        }
        $cycle = $bestLag !== null && $bestR >= $T['rhythmR'] ? $bestLag * 10 : (count($intervals) >= 3 ? $intervals[intdiv(count($intervals), 2)] : null);
        $hourly = [];
        for ($i = 0; $i < $n; $i++) {
            if ($c[$i] < 0) continue;
            $h = date('H', $at($i)); $hourly[$h] = ($hourly[$h] ?? 0) + ($c[$i] >= $T['activeC'] ? 1 : 0);
        }
        $firstMove = null; $lastMove = null;
        for ($i = $s0; $i < $s1; $i++) if ($c[$i] >= $T['activeC']) { $firstMove ??= $at($i); $lastMove = $at($i); }

        // ---- kobierzec: 30-min komórki od 18:30 do 08:00 (27, do 5.11.0 było 23 do 06:00), wartość = aktywne minuty, -1 = brak danych
        $carpet = array_fill(0, self::CARPET_CELLS, -1);
        for ($i = 0; $i < $n; $i++) {
            if ($c[$i] < 0) continue;
            $mod = ((int)date('G', $at($i)) * 60 + (int)date('i', $at($i)) - 1110 + 1440) % 1440;
            $cell = intdiv($mod, 30); if ($cell >= self::CARPET_CELLS) continue;
            $carpet[$cell] = max(0, $carpet[$cell]) + ($c[$i] >= $T['activeC'] ? 1 : 0);
        }

        // ---- zmiany pozycji i puste łóżeczko
        $changes = [];
        foreach ($pose as $k => $b) {
            [$bs, $be, $sp, $se, $lt] = array_pad(array_map('floatval', (array)$b), 5, 0);
            if ($k > 0 && $sp >= $T['poseThr'] && !$lt) $changes[] = ['at' => (int)$bs, 'score' => $sp];
        }

        // ---- strefy
        $z = (array)($d['zones'] ?? []);
        $zones = null;
        if (!empty($z['defined'])) {
            $tot = array_map('intval', (array)($z['total'] ?? [0, 0, 0, 0])); $sum = array_sum($tot);
            $zones = ['names' => $z['names'] ?? ['A', 'B', 'C', 'D'], 'cells' => $z['cells'] ?? [],
                      'pct' => array_map(static fn($v) => $sum ? round($v / $sum * 100, 1) : 0, $tot)];
            $hours = [];
            foreach ((array)($z['per5min'] ?? []) as $k => $row) {
                $h = date('H', $ws + 300 * $k);
                $hours[$h] ??= [0, 0, 0, 0];
                foreach ((array)$row as $q3 => $v) $hours[$h][$q3] += (int)$v;
            }
            $zones['hours'] = $hours;
        }

        // ---- dźwięk
        $au = (array)($d['audio'] ?? []);
        $audio = ['present' => !empty($au['present'])];
        if ($audio['present']) {
            $ev = [];
            foreach ((array)($au['events'] ?? []) as $e) {
                $s = (int)($e['start_ts'] ?? 0); $en = (int)($e['end_ts'] ?? $s);
                $by = false; $st = $state[max(0, min($n - 1, $idx($s)))] ?? '.';
                foreach ($parent ?? [] as $b) if ($s <= $b['end'] + 30 && $en >= $b['start'] - 30) { $by = true; break; }
                // przed położeniem, poza łóżeczkiem i po pobudce mikrofon słyszy pokój, nie noc dziecka
                $ev[] = ['start' => $s, 'dur' => (int)($e['dur_s'] ?? 0), 'kind' => (string)($e['kind'] ?? ''),
                         'db' => (float)($e['max_db'] ?? 0), 'parent' => $by, 'in' => $st !== 'o' && $st !== '.'];
            }
            $cry = array_values(array_filter($ev, static fn($e) => $e['kind'] === 'placz' && !$e['parent'] && $e['in']));
            $audio += [
                'events' => $ev,
                'cryCount' => self::episodes($cry, $T['cryJoinS']),
                'cryMin' => round(array_sum(array_column($cry, 'dur')) / 60, 1),
                'voiceCount' => count(array_filter($ev, static fn($e) => $e['kind'] === 'glos' && $e['in'])),
                'firstCry' => $cry ? $cry[0]['start'] : null,
                'level' => array_map('intval', (array)($au['level_1min'] ?? [])),
                'cls' => array_map('intval', (array)($au['class_1min'] ?? [])),
                'samples' => count((array)($au['samples'] ?? [])),
            ];
        }

        // ---- uspokajanie (9): jak skończyło się każde czuwanie i każdy płacz w łóżeczku
        $soothe = self::soothe($wakeList, $audio['events'] ?? [], $parent, $out, $sleepStart, $sleepEnd, $T);

        // ---- te same wskaźniki w stałych godzinach 20:00-6:00: porównanie nocy nie zależy od tego, jak długo pracuje kamera
        $fa = max($s0, $T['fixFrom'] - self::winOffset($ws)); $fb = min($s1, $T['fixTo'] - self::winOffset($ws));
        $fx = null;
        if ($fb - $fa >= 240) {
            $bl = $blockList($fa, $fb); $as = $cnt('s', $fa, $fb) + $cnt('n', $fa, $fb);
            $cryFx = 0; foreach ($audio['events'] ?? [] as $e) if ($e['kind'] === 'placz' && !$e['parent'] && $e['in'] && $e['start'] >= $at($fa) && $e['start'] < $at($fb)) $cryFx += $e['dur'];
            $fx = ['quietMin' => $cnt('s', $fa, $fb), 'asleepMin' => $as, 'awakeMin' => $cnt('w', $fa, $fb), 'calmPct' => $as ? round($cnt('s', $fa, $fb) / $as * 100, 1) : null,
                   'wakes' => count(array_filter($core['wakes'], static fn($w) => $w[0] >= $fa && $w[0] < $fb)),
                   'longestBlock' => $bl ? max(array_column($bl, 'min')) : 0, 'cryMin' => $audio['present'] ? round($cryFx / 60, 1) : null];
        }

        $onsetOk = $main && $main['status'] === 'ok';
        return [
            'tune' => self::TUNE_VERSION, 'v2' => $v2,
            'windowStart' => $ws, 'windowEnd' => $we,
            'placements' => $placements, 'removals' => $removals, 'outOfCrib' => $out, 'parent' => $parent,
            'onset' => $main ? [
                'placedAt' => $main['placedAt'], 'settledAt' => $main['settledAt'], 'minutes' => $main['minutes'],
                'status' => $main['status'], 'source' => $main['source'], 'confirmed' => $main['confirmed'],
                'class' => $onsetOk ? ($main['minutes'] < 10 ? 'szybko' : ($main['minutes'] <= 30 ? 'normalnie' : 'długo')) : null,
            ] : null,
            'sleepStart' => $sleepStart, 'sleepEnd' => $sleepEnd, 'sleepMin' => $quietTotal + $restless,
            'quietMin' => $quietTotal, 'restlessMin' => $restless, 'awakeMin' => $awake, 'state' => $state, 'fx' => $fx, 'soothe' => $soothe,
            'blocks' => array_slice($sorted, 0, 3), 'blockHalf1' => $half1, 'blockHalf2' => $half2,
            'longestBlock' => $sorted[0]['min'] ?? 0,
            'blocks30' => count(array_filter($blocks, static fn($b) => $b['min'] >= 30)),
            'blocks60' => count(array_filter($blocks, static fn($b) => $b['min'] >= 60)),
            'wakes' => $wakeList, 'wakeCount' => count($wakeList), 'firstWake' => $wakeList[0]['start'] ?? null,
            'rhythm' => ['curve5' => $a5, 'peaks' => $peaks, 'cycleMin' => $cycle, 'r' => round($bestR, 2),
                         'firstMove' => $firstMove, 'lastMove' => $lastMove, 'hourly' => $hourly],
            'carpet' => $carpet,
            'cMin' => $c,          // klatki z ruchem w każdej minucie okna (-1 = brak danych / poza łóżeczkiem)
            'positions' => ['changes' => $changes, 'count' => count($changes), 'blocks' => count($pose),
                            'empty' => $emptyTs, 'emptyRef' => !empty($d['pose']['empty_ref'])],
            'lie' => self::lie($posn),
            'zones' => $zones,
            'audio' => $audio,
            'weather' => $d['weather'] ?? null,
        ];
    }

    const CARPET_CELLS = 27;

    /** Ile minut po 18:30 zaczyna się okno (stałe godziny 20:00-6:00 liczone są od 18:30). */
    private static function winOffset(int $ws): int
    {
        return ((int)date('G', $ws) * 60 + (int)date('i', $ws) - 1110 + 1440) % 1440;
    }

    /** Puste łóżeczko wg wzorca: próg względny (jak w zapisywacz.py na t620), bo różnica zależy od oświetlenia i wzorca. */
    public static function emptyBlocks(array $pose): array
    {
        $bl = [];
        foreach ($pose as $b) { $b = array_pad(array_map('floatval', (array)$b), 5, 0); if ($b[3] >= 0 && $b[1] > $b[0]) $bl[] = $b; }
        if (count($bl) < 4) return [];
        $v = array_column($bl, 3); sort($v); $med = $v[intdiv(count($v), 2)];
        $e = array_values(array_filter($bl, static fn($b) => $b[3] < self::T['emptyRel'] * $med && $med - $b[3] >= self::T['emptyDiff']));
        if (count($e) > count($bl) / 2) return [];
        return array_map(static fn($b) => ['start' => (int)$b[0], 'end' => (int)$b[1]], $e);
    }

    /** Wizyty rodzica przy łóżeczku z t620 (`parent` = początki przedziałów po 5 s): [{start,end}], przerwy do 60 s łączone.
     *  Pojedyncze przedziały to zwykle duży ruch samego dziecka (na prawdziwych nocach), więc wizyta ma ich co najmniej 3. */
    public static function parentVisits(array $d): ?array
    {
        if (!array_key_exists('parent', $d) || !is_array($d['parent'])) return null;
        $p = array_map('intval', $d['parent']); sort($p);
        $out = [];
        foreach ($p as $t) {
            $k = count($out) - 1;
            if ($k >= 0 && $t - $out[$k]['end'] <= 60) { $out[$k]['end'] = $t + 5; $out[$k]['n']++; } else $out[] = ['start' => $t, 'end' => $t + 5, 'n' => 1];
        }
        return array_values(array_map(static fn($v) => ['start' => $v['start'], 'end' => $v['end']], array_filter($out, static fn($v) => $v['n'] >= 3)));
    }

    /** Liczba epizodów: zdarzenia z przerwą do $gap s to jeden epizod. */
    private static function episodes(array $ev, int $gap): int
    {
        $n = 0; $end = null;
        foreach ($ev as $e) { if ($end === null || $e['start'] - $end > $gap) $n++; $end = max($end ?? 0, $e['start'] + $e['dur']); }
        return $n;
    }

    /** Jak skończyły się czuwania i płacz: samo (bez rodzica), rodzic przy łóżeczku, karmienie. Bez danych o rodzicu
     *  wiadomo tylko, co skończyło się karmieniem. react = minuty od początku do rodzica. */
    private static function soothe(array $wakes, array $events, ?array $parent, array $out, int $from, int $to, array $T): array
    {
        $r = ['known' => $parent !== null, 'self' => 0, 'parent' => 0, 'feed' => 0, 'selfMin' => null, 'reactMin' => null, 'list' => []];
        $items = [];
        foreach ($wakes as $w) $items[] = ['start' => $w['start'], 'end' => $w['start'] + 60 * $w['min'], 'kind' => 'czuwanie', 'how' => $w['end'], 'react' => $w['react']];
        $cur = null; $cries = [];
        foreach ($events as $e) {
            if ($e['kind'] !== 'placz' || !$e['in'] || $e['start'] < $from || $e['start'] > $to) continue;
            if ($cur !== null && $e['start'] - $cur['end'] <= $T['cryJoinS']) $cur['end'] = max($cur['end'], $e['start'] + $e['dur']);
            else { if ($cur !== null) $cries[] = $cur; $cur = ['start' => $e['start'], 'end' => $e['start'] + $e['dur']]; }
        }
        if ($cur !== null) $cries[] = $cur;
        foreach ($cries as $c) {
            foreach ($items as $w) if ($c['start'] <= $w['end'] + 120 && $c['end'] >= $w['start'] - 120) continue 2;   // płacz w trakcie czuwania już jest
            $how = $parent !== null ? 'samo' : null; $react = null;
            foreach ($out as $o) if ($o['from'] >= $c['start'] - 60 && $o['from'] - $c['end'] <= 600) { $how = 'karmienie'; $react = max(0, intdiv($o['from'] - $c['start'], 60)); break; }
            if ($how !== 'karmienie') foreach ($parent ?? [] as $p) if ($p['end'] >= $c['start'] && $p['start'] <= min($c['end'] + 180, $c['start'] + $T['cryParentMin'] * 60)) {
                $how = 'rodzic'; $react = max(0, intdiv($p['start'] - $c['start'], 60)); break;
            }
            $items[] = ['start' => $c['start'], 'end' => $c['end'], 'kind' => 'placz', 'how' => $how, 'react' => $react];
        }
        usort($items, static fn($a, $b) => $a['start'] <=> $b['start']);
        $sm = []; $rm = [];
        foreach ($items as $i) {
            $min = max(1, (int)ceil(($i['end'] - $i['start']) / 60));
            if ($i['how'] === 'samo') { $r['self']++; $sm[] = $min; }
            elseif ($i['how'] === 'rodzic') { $r['parent']++; $rm[] = $i['react']; }
            elseif ($i['how'] === 'karmienie') { $r['feed']++; $rm[] = $i['react']; }
            $r['list'][] = ['start' => $i['start'], 'min' => $min, 'kind' => $i['kind'], 'how' => $i['how'], 'react' => $i['react']];
        }
        if ($sm) $r['selfMin'] = (int)round(SleepStats::median($sm));
        if ($rm) $r['reactMin'] = (int)round(SleepStats::median($rm));
        return $r;
    }

    /** Ułożenie dziecka z t620 (pozycja1.py): strona głowy L/P i (od 1.2027) plecy / bok / brzuch. */
    private static function lie(array $p): ?array
    {
        if (empty($p['present'])) return null;
        $pct = (array)($p['side_pct'] ?? []); $sv = (string)($p['side_1min'] ?? '');
        $l = substr_count($sv, 'L'); $r = substr_count($sv, 'P');
        $o = ['L' => $l + $r >= 30 ? (int)round($l / ($l + $r) * 100) : null, 'P' => $l + $r >= 30 ? 100 - (int)round($l / ($l + $r) * 100) : null,
              'sideMin' => $l + $r, 'turns' => count((array)($p['turns'] ?? [])), 'segs' => array_slice((array)($p['side_segs'] ?? []), 0, 200),
              'acc' => $p['model']['side']['acc'] ?? null, 'back' => null, 'flank' => null, 'belly' => null, 'lieAt' => []];
        $lv = (string)($p['lie_1min'] ?? '');
        if ($lv !== '') {
            $b = substr_count($lv, 'p'); $f = substr_count($lv, 'b'); $x = substr_count($lv, 'x');
            if ($b + $f + $x >= 30) $o = ['back' => $b, 'flank' => $f, 'belly' => $x] + $o;
            $o['lieAt'] = array_slice((array)($p['lie_events'] ?? []), 0, 40);
            $o['novel'] = (int)($p['novel'] ?? 0);
        }
        return $o;
    }
}
