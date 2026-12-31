<?php
/* ============================================================================
   STATYSTYKI NOCY Z KAMERY (wiele nocy) — docs/PROJEKT_ANALIZA_NOCY.md, rozdziały 5.4–5.5

   - analyses(): analiza każdej nocy (SleepAnalysis) z pamięcią podręczną data/noce/analiza/<noc>.json.
     Noc jest liczona ponownie, gdy zmieni się jej plik, wersja progów albo wpisy dziennika z tej doby.
   - stats(): ostatnia noc, trend tygodniowy, seria nocy, kobierzec, wpływ dnia na noc.
   ============================================================================ */
declare(strict_types=1);

final class SleepStats
{
    /** Próg pokazania zmiany tydzień do tygodnia (różnica średnich) i czy więcej = lepiej.
     *  5.12.0: wskaźniki snu liczone są w stałych godzinach 20:00-6:00 (SleepAnalysis: fx), więc wydłużenie pracy
     *  kamery (18.11 do 8:00) nie udaje poprawy; karmienia są z dziennika. */
    const WEEK_METRICS = [
        'fastH' => ['label' => 'Najdłuższa przerwa w karmieniu', 'unit' => 'h', 'thr' => 0.5, 'better' => 1, 'dec' => 1],
        'firstFeedClock' => ['label' => 'Pierwsze nocne karmienie', 'unit' => 'clock', 'thr' => 20, 'better' => 1, 'dec' => 0],
        'nightFeeds' => ['label' => 'Karmienia w nocy', 'unit' => '', 'thr' => 0.5, 'better' => -1, 'dec' => 1],
        'calmPct' => ['label' => 'Spokojna część snu', 'unit' => '%', 'thr' => 3, 'better' => 1, 'dec' => 0],
        'longestBlock' => ['label' => 'Najdłuższy blok bez ruchu', 'unit' => 'min', 'thr' => 15, 'better' => 1, 'dec' => 0],
        'settleMin' => ['label' => 'Zasypianie', 'unit' => 'min', 'thr' => 5, 'better' => -1, 'dec' => 0],
        'wakeCount' => ['label' => 'Wybudzenia', 'unit' => '', 'thr' => 0.7, 'better' => -1, 'dec' => 1],
        'awakeMin' => ['label' => 'Czuwanie w łóżeczku', 'unit' => 'min', 'thr' => 8, 'better' => -1, 'dec' => 0],
        'cryMin' => ['label' => 'Płacz', 'unit' => 'min', 'thr' => 3, 'better' => -1, 'dec' => 1],
        'positions' => ['label' => 'Zmiany pozycji', 'unit' => '', 'thr' => 1.5, 'better' => 0, 'dec' => 1],
    ];
    const MIN_WEEK_NIGHTS = 4;
    const INF_MIN_GROUP = 10;      // wpływ dnia: pokazujemy od 10 nocy w mniejszej grupie
    const INF_FIRM_GROUP = 20;     // do 20 nocy napis "wstępne"

    private static function cacheDir(): string { return SleepNights::dir() . '/analiza'; }

    /** Analizy nocy od najstarszej: [noc => analiza]; $only = jedna noc. */
    public static function analyses(array $entries, int $days = 400, ?string $only = null): array
    {
        $out = [];
        foreach (self::nightFiles($days, $only) as $night => $f) {
            $diary = self::nightDiary($entries, $night);
            $sig = self::nightSig($f, $diary);
            $cf = self::cacheDir() . '/' . $night . '.json';
            $hit = is_file($cf) ? json_decode((string)file_get_contents($cf), true) : null;
            if (is_array($hit) && ($hit['sig'] ?? '') === $sig) { $out[$night] = $hit['a']; continue; }
            $d = json_decode((string)file_get_contents($f), true);
            if (!is_array($d)) continue;
            $a = SleepAnalysis::analyze($d, $diary);
            $a['night'] = $night;
            $a['day'] = self::dayFeatures($night, $diary, $a);
            $a['metrics'] = SleepNights::metrics($d);
            $out[$night] = $a;
            if (!is_dir(self::cacheDir())) @mkdir(self::cacheDir(), 0775, true);
            @file_put_contents($cf . '.tmp', json_encode(['sig' => $sig, 'a' => $a], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
            @rename($cf . '.tmp', $cf);
        }
        ksort($out);
        return $out;
    }

    /**
     * 5.11.0: sen wg kamery dla Domain::sleepSessions — tylko pełne noce z dobrym pokryciem i rozpoznanym położeniem.
     * Sen = od zaśnięcia do porannego wyjęcia (albo końca pracy kamery), bez czasu poza łóżeczkiem i bez czuwania
     * (5.12.0: samo poruszanie się przez sen nie jest wybudzeniem - w 5.11.0 zaniżało to sen o połowę). Wynik trzymany w analiza/sen.json (podpis = pliki nocy + wpisy).
     */
    public static function cameraSleep(array $entries, int $days = 400): array
    {
        try {
            $files = self::nightFiles($days);
            if (!$files) return [];
            $cf = self::cacheDir() . '/sen.json';
            $mem = is_file($cf) ? json_decode((string)file_get_contents($cf), true) : null;
            if (!is_array($mem)) $mem = [];
            $out = []; $changed = false;
            foreach ($files as $night => $f) {
                $sig = self::nightSig($f, self::nightDiary($entries, $night));
                if (($mem[$night]['sig'] ?? '') !== $sig) {
                    $a = self::analyses($entries, 1, $night)[$night] ?? null;
                    $mem[$night] = ['sig' => $sig, 'n' => $a ? self::camNight($a) : null];
                    $changed = true;
                }
                if (!empty($mem[$night]['n'])) $out[] = $mem[$night]['n'];
            }
            if ($changed && is_dir(self::cacheDir())) {
                foreach (array_keys($mem) as $n) if (!is_file(SleepNights::dir() . '/noc_' . $n . '.json')) unset($mem[$n]);
                CsvRepository::atomicWrite($cf, (string)json_encode($mem));
            }
            return $out;
        } catch (Throwable $e) {
            error_log('cameraSleep: ' . $e->getMessage());
            return [];
        }
    }

    /** cameraSleep + noc, która właśnie trwa (kanał na żywo z t620). */
    public static function cameraSleepNow(array $entries, int $now, int $days = 400): array
    {
        $cam = self::cameraSleep($entries, $days);
        $live = Live::night($now);
        if ($live !== null) $cam[] = $live;
        return $cam;
    }

    /** Sen jednej nocy: ['night','placed','end','known','segs'] albo null, gdy nocy nie da się użyć. */
    public static function camNight(array $a): ?array
    {
        $m = $a['metrics'] ?? [];
        if (empty($a['v2']) || empty($m['complete']) || ($m['rating'] ?? '') === 'brak-danych' || empty($a['onset'])) return null;
        $from = (int)$a['sleepStart']; $to = (int)$a['sleepEnd'];
        if ($to - $from < 3600) return null;
        $known = false;
        foreach ((array)$a['removals'] as $r) if ($r['kind'] === 'pobudka' && (int)$r['at'] === $to) $known = true;
        $cut = [];
        foreach ((array)$a['outOfCrib'] as $o) $cut[] = [(int)$o['from'], (int)$o['to']];
        foreach ((array)$a['wakes'] as $w) $cut[] = [(int)$w['start'], (int)$w['start'] + 60 * (int)$w['min']];
        sort($cut);
        $segs = []; $cur = $from;
        foreach ($cut as [$x, $y]) {
            if ($x - $cur >= 300) $segs[] = [$cur, min($x, $to)];
            $cur = max($cur, $y);
        }
        if ($to - $cur >= 300) $segs[] = [$cur, $to];
        $round = static fn(int $t): int => intdiv($t, 60) * 60;
        $segs = array_map(static fn($s) => [$round($s[0]), $round($s[1])], $segs);
        return $segs ? ['night' => $a['night'], 'placed' => $round((int)$a['onset']['placedAt']), 'end' => $round($to), 'known' => $known, 'segs' => $segs] : null;
    }

    /** Pliki nocy od najstarszej: [noc => ścieżka]. */
    private static function nightFiles(int $days, ?string $only = null): array
    {
        $files = glob(SleepNights::dir() . '/noc_*.json') ?: [];
        sort($files);
        $out = [];
        foreach ($files as $f) { $n = substr(basename($f), 4, 10); if ($only === null || $n === $only) $out[$n] = $f; }
        return $only === null ? array_slice($out, -max(1, $days), null, true) : $out;
    }
    private static function nightDiary(array $entries, string $night): array
    {
        $base = strtotime($night . ' 00:00');
        return SleepAnalysis::diaryRows($entries, $base - 86400, $base + 36 * 3600);
    }
    private static function nightSig(string $f, array $diary): string
    {
        return md5(filemtime($f) . ':' . filesize($f) . ':' . SleepAnalysis::TUNE_VERSION . ':' . json_encode($diary));
    }

    /** Cechy dnia przed nocą z dziennika (kąpiel, karmienia, drzemki) + temperatura. */
    public static function dayFeatures(string $night, array $diary, array $a): array
    {
        $base = strtotime($night . ' 00:00');
        $evening = $base + 20 * 3600 + 1800;            // 20:30
        $bath = null; $feeds24 = []; $feedsEve = []; $feedsNight = []; $nap = 0;
        foreach ($diary as [$ts, $type]) {
            if ($type === 'KAPIEL' && $ts >= $base && $ts < $base + 86400) $bath = $ts;
            if (SleepAnalysis::isFeed($type)) {
                $minute = intdiv($ts, 60);          // mleko mieszane = 2 wiersze w tej samej minucie
                if ($ts >= $evening - 86400 && $ts < $evening) $feeds24[$minute] = true;
                if ($ts >= $base + 18 * 3600 && $ts < $evening) $feedsEve[$minute] = true;
                if ($ts >= $a['sleepStart'] && $ts <= $a['sleepEnd']) $feedsNight[$minute] = true;
            }
        }
        // 5.11.0: drzemki z tych samych sesji co reszta strony (przycisk przed szacunkiem), wycinek 7:00-19:00
        $rows = [];
        foreach ($diary as $r) if ($r[1] === 'SEN_START' || $r[1] === 'SEN_STOP') {
            $rows[] = ['date' => date('Y-m-d', $r[0]), 'time' => date('H:i', $r[0]), 'type' => $r[1], 'auto' => SleepAnalysis::isAutoSleep($r) ? 1 : 0];
        }
        foreach (Domain::rowSleepSessions($rows, $base + 36 * 3600) as $s) {
            if ($s['open']) continue;
            $o = min($s['stop'], $base + 19 * 3600) - max($s['start'], $base + 7 * 3600);
            if ($o > 0) $nap += min(240, intdiv($o, 60));
        }
        $w = (array)($a['weather'] ?? []);
        // 5.12.0: pierwsze karmienie po 22:00 i najdłuższa przerwa w karmieniu nocą (z dziennika)
        $f = [];
        foreach ($diary as [$ts, $type]) if (SleepAnalysis::isFeed($type)) $f[intdiv($ts, 60) * 60] = true;
        $ng = self::nightGaps(array_keys($f), $base);
        return [
            'firstFeedClock' => $ng['first'] !== null ? (int)round(($ng['first'] - $base - 1110 * 60) / 60) : null, 'fastH' => $ng['fastH'],
            'bath' => $bath !== null, 'bathAt' => $bath,
            'feeds24' => count($feeds24), 'feedsEvening' => count($feedsEve), 'nightFeeds' => count($feedsNight),
            'daySleepMin' => $nap,
            'tempDay' => isset($w['day_mean']) ? (float)$w['day_mean'] : null,
            'tempNight' => isset($w['night_min']) ? (float)$w['night_min'] : null,
        ];
    }

    /** Nocne karmienia jednej doby: pierwsze między 22:00 a 9:00 i najdłuższa przerwa między karmieniami od 17:00 do 11:00 (h). */
    public static function nightGaps(array $feeds, int $base): array
    {
        sort($feeds); $first = null; $prev = null; $gap = 0; $n = 0; $from = null;
        foreach ($feeds as $t) {
            if ($t < $base + 17 * 3600 || $t > $base + 35 * 3600) continue;
            if ($first === null && $t >= $base + 22 * 3600 && $t <= $base + 33 * 3600) $first = $t;
            if ($prev !== null && $t - $prev > $gap) { $gap = $t - $prev; $from = $prev; }
            $prev = $t; $n++;
        }
        // ponad 16 h to brak wpisów, a nie przerwa w karmieniu
        return ['first' => $first, 'fastH' => $n >= 2 && $gap <= 16 * 3600 ? round($gap / 3600, 2) : null, 'from' => $from];
    }

    /** Wartości do trendu i wpływu dnia (null = brak). */
    public static function values(array $a): array
    {
        $ok = ($a['onset']['status'] ?? '') === 'ok';
        $fw = $a['firstWake'] ?? null;
        if (!self::usable($a)) return [];
        $fx = $a['fx'] ?? null;
        return [
            'quietH' => $fx ? round($fx['quietMin'] / 60, 2) : null,
            'calmPct' => $fx['calmPct'] ?? null,
            'longestBlock' => $fx['longestBlock'] ?? null,
            'settleMin' => $ok ? $a['onset']['minutes'] : null,
            'wakeCount' => $fx['wakes'] ?? null, 'awakeMin' => $fx['awakeMin'] ?? null,
            'firstWakeClock' => $fw ? ((int)date('G', $fw) * 60 + (int)date('i', $fw) - 1110 + 1440) % 1440 : null,
            'cryMin' => $fx['cryMin'] ?? null,
            'nightFeeds' => $a['day']['nightFeeds'], 'firstFeedClock' => $a['day']['firstFeedClock'], 'fastH' => $a['day']['fastH'],
            'positions' => $a['v2'] ? $a['positions']['count'] : null,
        ];
    }

    /** Czy noc nadaje się do porównań (pełna i kamera widziała większość nocy). */
    public static function usable(array $a): bool
    {
        return !empty($a['metrics']['complete']) && ($a['metrics']['rating'] ?? '') !== 'brak-danych';
    }

    /* ---------------- ocena nocy (2): względem własnych ostatnich 14 nocy ---------------- */

    const RATE_NIGHTS = 14, RATE_MIN = 5;
    /** wskaźnik => [waga, znak (1 = więcej lepiej), najmniejszy rozrzut, żeby drobna różnica nie zmieniała oceny] */
    const RATE_BY = ['calmPct' => [1.0, 1, 3.0], 'awakeMin' => [1.0, -1, 10.0], 'wakes' => [0.5, -1, 1.5], 'cryMin' => [0.5, -1, 3.0]];

    /**
     * Dopisuje ocenę do analiz (od najstarszej): spokojna = spokojniejsza niż zwykle, umiarkowana = typowa,
     * niespokojna = mniej spokojna niż zwykle (nazwy kluczy bez zmian: czyta je też starszy firmware).
     * Do 5.11.0 progi były stałe i 60 z 60 prawdziwych nocy miało ocenę „niespokojna”.
     */
    public static function rate(array $all): array
    {
        $hist = [];
        foreach ($all as $k => $a) {
            $all[$k]['vsUsual'] = null;
            if (!self::usable($a) || empty($a['fx'])) continue;
            $prev = array_slice($hist, -self::RATE_NIGHTS);
            $all[$k]['metrics']['rating'] = 'umiarkowana';
            if (count($prev) >= self::RATE_MIN) {
                $sum = 0.0; $w = 0.0; $why = [];
                foreach (self::RATE_BY as $m => [$wt, $sign, $floor]) {
                    $x = $a['fx'][$m] ?? null; if ($x === null) continue;
                    $v = array_values(array_filter(array_column($prev, $m), static fn($q) => $q !== null));
                    if (count($v) < self::RATE_MIN) continue;
                    $med = self::median($v); $mad = self::median(array_map(static fn($q) => abs($q - $med), $v));
                    $z = max(-3.0, min(3.0, $sign * ($x - $med) / max($floor, 1.4826 * $mad)));
                    $sum += $wt * $z; $w += $wt; $why[$m] = ['v' => $x, 'med' => round($med, 1)];
                }
                $score = $w > 0 ? $sum / $w : 0.0;
                $all[$k]['metrics']['rating'] = $score >= 0.6 ? 'spokojna' : ($score <= -0.6 ? 'niespokojna' : 'umiarkowana');
                $all[$k]['vsUsual'] = ['score' => round($score, 2), 'n' => count($prev), 'by' => $why];
            }
            $hist[] = $a['fx'];
        }
        return $all;
    }

    /** Analizy ostatnich $days nocy z oceną (wczytuje 14 wcześniejszych nocy do porównania); $only = jedna noc. */
    public static function rated(array $entries, int $days = 400, ?string $only = null): array
    {
        if ($only !== null) {
            $names = array_keys(self::nightFiles(100000)); $names = array_slice(array_values(array_filter($names, static fn($n) => $n <= $only)), -(self::RATE_NIGHTS + 4));
            $all = []; foreach ($names as $n) $all += self::analyses($entries, 1, $n);
            $all = self::rate($all);
            return isset($all[$only]) ? [$only => $all[$only]] : [];
        }
        return array_slice(self::rate(self::analyses($entries, $days + self::RATE_NIGHTS + 4)), -max(1, $days), null, true);
    }

    /** Skrót nocy dla listy, /api/status i urządzenia. */
    public static function brief(array $a): array
    {
        $m = $a['metrics'];
        return [
            'night' => $a['night'], 'rating' => $m['rating'],
            // 5.12.0: spokojna część snu (dawniej: minuty bez ruchu w całym oknie, także przed położeniem)
            'quietPct' => $a['sleepMin'] > 0 ? round($a['quietMin'] / $a['sleepMin'] * 100, 1) : $m['quietPct'],
            'complete' => $m['complete'],
            'settleMin' => $a['onset']['minutes'] ?? null, 'settleStatus' => $a['onset']['status'] ?? null,
            'settleClass' => $a['onset']['class'] ?? null,
            'placedAt' => $a['onset']['placedAt'] ?? null, 'settledAt' => $a['onset']['settledAt'] ?? null,
            'longestBlock' => $a['longestBlock'], 'quietMin' => $a['quietMin'], 'sleepMin' => $a['sleepMin'],
            'awakeMin' => $a['awakeMin'], 'restlessMin' => $a['restlessMin'], 'wakeCount' => $a['wakeCount'], 'positions' => $a['v2'] ? $a['positions']['count'] : null,
            'cryMin' => $a['audio']['present'] ? $a['audio']['cryMin'] : null,
            'cryCount' => $a['audio']['present'] ? $a['audio']['cryCount'] : null,
            'cycleMin' => $a['rhythm']['cycleMin'], 'tempNight' => $a['day']['tempNight'],
            'vsUsual' => $a['vsUsual'] ?? null,   // zagnieżdżone, więc OSTATNIE: urządzenie czyta camNight do pierwszej klamry „}”
        ];
    }

    /** Skrót dla urządzenia ESP32 (widok "Noc z kamery" na karcie Sen): płaski obiekt z samymi
     *  liczbami i krótkimi tekstami, bo firmware czyta go prostym wyszukiwaniem kluczy.
     *  strip: 27 znaków (5.12.0; wcześniej 23 do 06:00) = pół godziny od 18:30 do 08:00: '-' brak danych, 'o' poza łóżeczkiem,
     *  '0'..'9' ruch (minuty z ruchem / 2, maks. 9); cry: 27 znaków '0'/'1' (płacz w tym półgodzinie);
     *  wk: do 7 ostatnich nocy "d.mm:zasypianie:spokój_h*10:ocena" rozdzielone ';'
     *  (zasypianie -1 brak, -2 sen aktywny; ocena 1 spokojniejsza niż zwykle, 2 typowa, 3 mniej spokojna, 4 mało danych). */
    public static function device(array $entries, ?array $an16 = null): ?array
    {
        $all = array_values($an16 ?? self::rated($entries, 16));
        $done = array_values(array_filter($all, static fn($a) => !empty($a['metrics']['complete'])));
        if (!$done) return null;
        $a = $done[count($done) - 1];
        $hm = static fn($ts) => $ts ? date('H:i', (int)$ts) : '';
        $rate = static fn($r) => ['spokojna' => 1, 'umiarkowana' => 2, 'niespokojna' => 3][$r] ?? 4;
        $cell = static fn($ts) => intdiv(((int)date('G', $ts) * 60 + (int)date('i', $ts) - 1110 + 1440) % 1440, 30);

        $strip = '';
        foreach ($a['carpet'] as $v) $strip .= $v < 0 ? '-' : (string)min(9, (int)ceil($v / 2));
        $cells = SleepAnalysis::CARPET_CELLS; $outMin = array_fill(0, $cells, 0);
        foreach ((array)$a['outOfCrib'] as $o) {
            for ($t = (int)$o['from']; $t < (int)$o['to']; $t += 60) { $k = $cell($t); if ($k < $cells) $outMin[$k]++; }
        }
        foreach ($outMin as $k => $m) if ($m >= 10) $strip[$k] = 'o';
        $cry = str_repeat('0', $cells);
        if (!empty($a['audio']['present'])) foreach ($a['audio']['events'] as $e) {
            if ($e['kind'] !== 'placz' || $e['parent'] || !$e['in']) continue;
            $k = $cell($e['start']); if ($k < $cells) $cry[$k] = '1';
        }

        // ostatnie 7 nocy i porównanie z 7 wcześniejszymi
        $rows = [];
        foreach ($done as $n) {
            $v = self::values($n);
            if (!$v) continue;
            $st = $n['onset']['status'] ?? '';
            $rows[] = ['label' => (int)substr($n['night'], 8, 2) . '.' . substr($n['night'], 5, 2),
                       'settle' => $v['settleMin'] !== null ? (int)round($v['settleMin']) : ($st === 'aktywny' ? -2 : -1),
                       'quietH' => (float)$v['quietH'], 'rating' => $rate($n['metrics']['rating'] ?? '')];
        }
        $wkRows = array_slice($rows, -7);
        $prevRows = array_slice($rows, -14, max(0, count($rows) - 7));
        $wk = implode(';', array_map(static fn($r) => $r['label'] . ':' . $r['settle'] . ':' . (int)round($r['quietH'] * 10) . ':' . $r['rating'], $wkRows));
        $set = static fn($rs) => array_values(array_map(static fn($r) => $r['settle'], array_filter($rs, static fn($r) => $r['settle'] >= 0)));
        $qh = static fn($rs) => array_map(static fn($r) => $r['quietH'], $rs);
        $fmtH = static fn($h) => str_replace('.', ',', number_format($h, 1));
        $parts = [];
        [$s1, $s0] = [$set($wkRows), $set($prevRows)];
        if (count($s1) >= self::MIN_WEEK_NIGHTS && count($s0) >= self::MIN_WEEK_NIGHTS)
            $parts[] = 'zasypia ' . (int)round(self::median($s1)) . ' min (wcześniej ' . (int)round(self::median($s0)) . ')';
        [$q1, $q0] = [$qh($wkRows), $qh($prevRows)];
        if (count($q1) >= self::MIN_WEEK_NIGHTS && count($q0) >= self::MIN_WEEK_NIGHTS)
            $parts[] = 'spokój ' . $fmtH(array_sum($q1) / count($q1)) . ' h (' . $fmtH(array_sum($q0) / count($q0)) . ' h)';
        $cmp = $parts ? '7 nocy: ' . implode(', ', $parts)
                      : 'Porównanie tygodni po 14 nocach (jest ' . count($rows) . ')';

        $on = $a['onset'] ?? null;
        return [
            'night' => $a['night'], 'rating' => $rate($a['metrics']['rating'] ?? ''),
            'settleStatus' => $on['status'] ?? '', 'settleMin' => ($on['status'] ?? '') === 'ok' ? (int)$on['minutes'] : -1,
            'placed' => $hm($on['placedAt'] ?? null), 'settled' => $hm($on['settledAt'] ?? null),
            'sleepFrom' => $hm($a['sleepStart']), 'sleepTo' => $hm($a['sleepEnd']),
            'quietPct' => (int)round(self::brief($a)['quietPct'] ?? 0), 'longestBlock' => (int)$a['longestBlock'],
            'sleepMin' => (int)$a['sleepMin'], 'awakeMin' => (int)$a['awakeMin'],
            'wakeCount' => (int)$a['wakeCount'],
            'cryCount' => !empty($a['audio']['present']) ? (int)$a['audio']['cryCount'] : -1,
            'strip' => $strip, 'cry' => $cry, 'wk' => $wk, 'cmp' => $cmp,
        ];
    }

    /** stats() z pamięcią (B1): wynik liczony ponownie tylko po nowej/zmienionej nocy, zmianie dziennika,
     *  wersji progów albo zmianie dnia. Podpis: pliki nocy z zakresu (nazwa, mtime, rozmiar) + dziennik. */
    public static function stats(array $entries, int $days = 120): array
    {
        $files = glob(SleepNights::dir() . '/noc_*.json') ?: [];
        sort($files);
        $sigParts = [SleepAnalysis::TUNE_VERSION, self::STATS_VERSION, $days, date('Y-m-d'), md5(json_encode($entries))];
        foreach (array_slice($files, -max(1, $days)) as $f) $sigParts[] = basename($f) . ':' . @filemtime($f) . ':' . @filesize($f);
        $sig = md5(implode('|', $sigParts));
        $cf = self::cacheDir() . '/stats_' . $days . '.json';
        $hit = is_file($cf) ? json_decode((string)file_get_contents($cf), true) : null;
        if (is_array($hit) && ($hit['sig'] ?? '') === $sig && isset($hit['s'])) return $hit['s'];
        $out = self::computeStats($entries, $days);
        if (!is_dir(self::cacheDir())) @mkdir(self::cacheDir(), 0775, true);
        @file_put_contents($cf . '.tmp', json_encode(['sig' => $sig, 's' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @rename($cf . '.tmp', $cf);
        return $out;
    }

    const STATS_VERSION = 4;   // zmiana sposobu liczenia stats() unieważnia pamięć

    private static function computeStats(array $entries, int $days): array
    {
        $all = self::rated($entries, $days);
        $nights = array_values($all);
        $last = null;
        for ($i = count($nights) - 1; $i >= 0; $i--) if (!empty($nights[$i]['metrics']['complete'])) { $last = $nights[$i]; break; }
        $last ??= $nights ? $nights[count($nights) - 1] : null;

        // seria nocy
        $series = [];
        foreach ($nights as $a) $series[] = ['night' => $a['night'], 'v' => self::values($a), 'rating' => $a['metrics']['rating'],
                                             'carpet' => $a['carpet'], 'day' => $a['day'],
                                             'side' => $a['lie']['L'] ?? null, 'lie' => isset($a['lie']['back']) ? [$a['lie']['back'], $a['lie']['flank'], $a['lie']['belly']] : null];

        // tygodnie (ISO, poniedziałek-niedziela wg daty wieczoru)
        $weeks = [];
        foreach ($series as $s) {
            if (!$s['v']) continue;
            $ts = strtotime($s['night']); $key = date('o-\WW', $ts);
            $weeks[$key] ??= ['week' => $key, 'from' => date('Y-m-d', strtotime('monday this week', $ts)), 'n' => 0, 'vals' => []];
            $weeks[$key]['n']++;
            foreach ($s['v'] as $k => $v) if ($v !== null) $weeks[$key]['vals'][$k][] = $v;
        }
        ksort($weeks); $weeks = array_values($weeks);
        foreach ($weeks as $i => &$w) {
            $w['mean'] = [];
            foreach (self::WEEK_METRICS as $k => $meta) {
                $arr = $w['vals'][$k] ?? [];
                $w['mean'][$k] = $arr ? round(($k === 'settleMin' ? self::median($arr) : array_sum($arr) / count($arr)), 2) : null;
                $w['count'][$k] = count($arr);
            }
            $w['delta'] = [];
            if ($i > 0) {
                $p = $weeks[$i - 1];
                foreach (self::WEEK_METRICS as $k => $meta) {
                    $a = $w['mean'][$k]; $b = $p['mean'][$k] ?? null;
                    if ($a === null || $b === null) continue;
                    $enough = ($w['count'][$k] ?? 0) >= self::MIN_WEEK_NIGHTS && ($p['count'][$k] ?? 0) >= self::MIN_WEEK_NIGHTS;
                    $d = round($a - $b, 2);
                    $dir = !$enough ? 'malo' : (abs($d) < $meta['thr'] ? 'bez-zmian' : ($d > 0 ? 'w-gore' : 'w-dol'));
                    $good = ($dir === 'w-gore' || $dir === 'w-dol') && $meta['better'] !== 0 ? (($d > 0) === ($meta['better'] > 0)) : null;
                    $w['delta'][$k] = ['d' => $d, 'dir' => $dir, 'good' => $good];
                }
            }
            unset($w['vals']);
        }
        unset($w);

        return [
            'last' => $last ? self::lastView($last) : null,
            'weeks' => array_slice($weeks, -6),
            'weekMetrics' => self::WEEK_METRICS,
            'series' => $series,
            'influence' => self::influence($series),
            'feeds' => self::feedNights($entries, 120),
            'nights' => count($nights),
            'tune' => SleepAnalysis::TUNE_VERSION,
        ];
    }

    /** Pora pierwszego nocnego karmienia i najdłuższa przerwa noc po nocy — z dziennika, także sprzed kamery (7). */
    private static function feedNights(array $entries, int $days): array
    {
        $all = [];
        foreach ($entries as $e) if (SleepAnalysis::isFeed((string)$e['type'])) { $t = Domain::ts((string)$e['date'], (string)$e['time']); if ($t !== null) $all[$t] = true; }
        $all = array_keys($all); sort($all); $out = []; $n = count($all); $j = 0;
        for ($d = $days; $d >= 1; $d--) {
            $night = date('Y-m-d', strtotime("-$d day")); $base = strtotime($night . ' 00:00');
            while ($j < $n && $all[$j] < $base + 17 * 3600) $j++;
            $f = []; for ($k = $j; $k < $n && $all[$k] <= $base + 35 * 3600; $k++) $f[] = $all[$k];
            if (count($f) < 2) continue;
            $g = self::nightGaps($f, $base);
            if ($g['fastH'] === null) continue;
            $out[] = ['night' => $night, 'first' => $g['first'] !== null ? (int)round(($g['first'] - $base) / 60) - 1110 : null, 'fastH' => $g['fastH']];
        }
        return $out;
    }

    private static function lastView(array $a): array
    {
        return self::brief($a) + ['blocks' => $a['blocks'], 'blockHalf1' => $a['blockHalf1'], 'blockHalf2' => $a['blockHalf2'],
            'firstWake' => $a['firstWake'], 'rhythmR' => $a['rhythm']['r'], 'day' => $a['day'], 'v2' => $a['v2'],
            'audioPresent' => $a['audio']['present'], 'weather' => $a['weather'],
            'soothe' => array_diff_key($a['soothe'], ['list' => 1]), 'lie' => $a['lie'] !== null ? array_diff_key($a['lie'], ['segs' => 1]) : null];
    }

    /* ---------------- karmienia widziane przez kamerę (6) ---------------- */

    private static function dismissedFile(): string { return self::cacheDir() . '/nie_karmienia.json'; }
    private static function dismissed(): array
    {
        $d = is_file(self::dismissedFile()) ? json_decode((string)file_get_contents(self::dismissedFile()), true) : null;
        return is_array($d) ? array_map('intval', $d) : [];
    }

    /** Wyjęcia z łóżeczka (>= 8 min, z powrotem) z ostatnich 2 nocy, przy których nie ma karmienia w dzienniku ani odrzucenia. */
    public static function feedSuggestions(array $entries): array
    {
        try {
            $no = self::dismissed(); $out = [];
            foreach (self::analyses($entries, 2) as $night => $a) {
                if (time() - strtotime($night . ' 12:00') > 3 * 86400) continue;
                foreach ($a['outOfCrib'] as $o) {
                    if ($o['feedAt'] !== null || !$o['back'] || $o['to'] - $o['from'] < 480) continue;
                    foreach ($no as $t) if (abs($t - $o['from']) <= 300) continue 2;
                    $out[] = ['night' => $night, 'from' => $o['from'], 'to' => $o['to'], 'min' => intdiv($o['to'] - $o['from'], 60)];
                }
            }
            return $out;
        } catch (Throwable $e) {
            error_log('feedSuggestions: ' . $e->getMessage());
            return [];
        }
    }

    public static function dismissFeed(int $from): bool
    {
        $d = self::dismissed(); $d[] = $from;
        if (!is_dir(self::cacheDir()) && !@mkdir(self::cacheDir(), 0775, true)) return false;
        return CsvRepository::atomicWrite(self::dismissedFile(), (string)json_encode(array_slice(array_values(array_unique($d)), -200)));
    }

    /* ---------------- wpływ dnia na noc ---------------- */

    const FACTORS = [
        'bath' => ['label' => 'Kąpiel tego dnia', 'type' => 'bin', 'yes' => 'z kąpielą', 'no' => 'bez kąpieli'],
        'feeds24' => ['label' => 'Liczba karmień w ciągu doby', 'type' => 'num', 'unit' => ''],
        'feedsEvening' => ['label' => 'Karmienia wieczorem (18:00–20:30)', 'type' => 'num', 'unit' => ''],
        'daySleepMin' => ['label' => 'Drzemki w dzień', 'type' => 'num', 'unit' => 'min'],
        'tempDay' => ['label' => 'Temperatura na zewnątrz w dzień', 'type' => 'num', 'unit' => '°C'],
        'tempNight' => ['label' => 'Temperatura na zewnątrz w nocy (min.)', 'type' => 'num', 'unit' => '°C'],
    ];
    const OUTCOMES = [
        'quietH' => ['label' => 'spokojny sen', 'unit' => 'h', 'better' => 1],
        'longestBlock' => ['label' => 'najdłuższy blok', 'unit' => 'min', 'better' => 1],
        'settleMin' => ['label' => 'zasypianie', 'unit' => 'min', 'better' => -1],
        'wakeCount' => ['label' => 'przebudzenia', 'unit' => '', 'better' => -1],
    ];

    public static function influence(array $series): array
    {
        // reszty: wartość minus mediana nocy z ±7 dni (usuwa trend wieku dziecka)
        $res = [];
        foreach (array_keys(self::OUTCOMES) as $k) {
            foreach ($series as $i => $s) {
                $v = $s['v'][$k] ?? null; if ($v === null) continue;
                $t = strtotime($s['night']); $near = [];
                foreach ($series as $s2) {
                    $v2 = $s2['v'][$k] ?? null;
                    if ($v2 !== null && abs(strtotime($s2['night']) - $t) <= 7 * 86400) $near[] = $v2;
                }
                $res[$k][$i] = $v - self::median($near);
            }
        }
        mt_srand(20261102);
        $out = [];
        foreach (self::FACTORS as $f => $meta) {
            $item = ['factor' => $f, 'label' => $meta['label'], 'type' => $meta['type'], 'outcomes' => []];
            $minN = PHP_INT_MAX;
            foreach (self::OUTCOMES as $k => $om) {
                $xs = []; $ys = [];
                foreach ($series as $i => $s) {
                    if (!isset($res[$k][$i])) continue;
                    $x = $s['day'][$f] ?? null; if ($x === null) continue;
                    $xs[] = $meta['type'] === 'bin' ? ($x ? 1 : 0) : (float)$x; $ys[] = $res[$k][$i];
                }
                if ($meta['type'] === 'bin') {
                    $n1 = array_sum($xs); $n0 = count($xs) - $n1; $small = min($n1, $n0);
                    $minN = min($minN, $small);
                    $o = ['outcome' => $k, 'label' => $om['label'], 'unit' => $om['unit'], 'better' => $om['better'], 'n1' => $n1, 'n0' => $n0];
                    if ($small >= self::INF_MIN_GROUP) {
                        $diff = self::groupDiff($xs, $ys);
                        $o += ['diff' => round($diff, 2), 'p' => self::permP($xs, $ys, $diff, 'bin')];
                    }
                } else {
                    $minN = min($minN, count($xs));
                    $o = ['outcome' => $k, 'label' => $om['label'], 'unit' => $om['unit'], 'better' => $om['better'], 'n' => count($xs)];
                    if (count($xs) >= self::INF_MIN_GROUP) {
                        $rho = self::spearman($xs, $ys);
                        $o += ['rho' => round($rho, 2), 'p' => self::permP($xs, $ys, $rho, 'num')];
                    }
                }
                $item['outcomes'][] = $o;
            }
            $minN = $minN === PHP_INT_MAX ? 0 : $minN;
            $item['n'] = $minN;
            $item['status'] = $minN < self::INF_MIN_GROUP ? 'za-malo' : ($minN < self::INF_FIRM_GROUP ? 'wstepne' : 'ok');
            if ($meta['type'] === 'num') {   // ta sama wartość prawie każdej nocy - nie ma czego porównywać
                $vals = [];
                foreach ($series as $s) if (($s['day'][$f] ?? null) !== null) $vals[(string)$s['day'][$f]] = true;
                if (count($vals) < 3) { $item['status'] = 'brak-zmiennosci'; foreach ($item['outcomes'] as &$o) unset($o['rho'], $o['p']); unset($o); }
            }
            $item['need'] = self::INF_MIN_GROUP;
            $out[] = $item;
        }
        return $out;
    }

    private static function groupDiff(array $xs, array $ys): float
    {
        $a = []; $b = [];
        foreach ($xs as $i => $x) { if ($x) $a[] = $ys[$i]; else $b[] = $ys[$i]; }
        return ($a ? array_sum($a) / count($a) : 0) - ($b ? array_sum($b) / count($b) : 0);
    }

    /** Test permutacyjny (B1): rangi i sumy liczone raz, w pętli tylko tasowanie i iloczyn skalarny O(n)
     *  (dla czynników 0/1 suma w grupie "tak"). Tasowanie jak wcześniej (Fisher-Yates od tej samej kopii),
     *  więc wyniki są te same. Wczesne zatrzymanie (Besag-Clifford): partie po 100; gdy po >= 200 losowaniach
     *  odsetek trafień >= 0,15 (p wyraźnie > 0,1, próg strony), dalsze losowania niczego nie zmienią. */
    private static function permP(array $xs, array $ys, float $obs, string $type, int $iter = 1500): float
    {
        $xs = array_values($xs); $ys = array_values($ys);
        $n = count($ys); $thr = abs($obs) - 1e-12; $hit = 0; $k = 0;
        if ($type === 'bin') {
            $n1 = 0; foreach ($xs as $x) if ($x) $n1++;
            $n0 = $n - $n1; $all = array_sum($ys); $base = $ys;
        } else {
            if ($n < 3) return 1.0;
            $rx = self::ranks($xs); $ry = self::ranks($ys);
            $mx = array_sum($rx) / $n; $my = array_sum($ry) / $n;
            $dx = []; $base = []; $sxx = 0.0; $syy = 0.0;
            for ($i = 0; $i < $n; $i++) { $dx[$i] = $rx[$i] - $mx; $base[$i] = $ry[$i] - $my; $sxx += $dx[$i] ** 2; $syy += $base[$i] ** 2; }
            $den = ($sxx > 0 && $syy > 0) ? sqrt($sxx * $syy) : 0.0;
        }
        while ($k < $iter) {
            $end = min($iter, $k + 100);
            for (; $k < $end; $k++) {
                $sh = $base;
                for ($i = $n - 1; $i > 0; $i--) { $j = mt_rand(0, $i); $t = $sh[$i]; $sh[$i] = $sh[$j]; $sh[$j] = $t; }
                if ($type === 'bin') {
                    $s1 = 0.0; for ($i = 0; $i < $n; $i++) if ($xs[$i]) $s1 += $sh[$i];
                    $v = ($n1 ? $s1 / $n1 : 0) - ($n0 ? ($all - $s1) / $n0 : 0);
                } else {
                    if ($den == 0.0) $v = 0.0;
                    else { $sxy = 0.0; for ($i = 0; $i < $n; $i++) $sxy += $dx[$i] * $sh[$i]; $v = $sxy / $den; }
                }
                if (abs($v) >= $thr) $hit++;
            }
            if ($k >= 200 && $hit >= 0.15 * $k) break;
        }
        return round(($hit + 1) / ($k + 1), 3);
    }

    private static function ranks(array $v): array
    {
        $idx = array_keys($v); usort($idx, static fn($a, $b) => $v[$a] <=> $v[$b]);
        $r = []; $i = 0; $n = count($idx);
        while ($i < $n) {
            $j = $i; while ($j + 1 < $n && $v[$idx[$j + 1]] == $v[$idx[$i]]) $j++;
            for ($k = $i; $k <= $j; $k++) $r[$idx[$k]] = ($i + $j) / 2 + 1;
            $i = $j + 1;
        }
        ksort($r); return array_values($r);
    }

    public static function spearman(array $x, array $y): float
    {
        $n = count($x); if ($n < 3) return 0.0;
        $rx = self::ranks($x); $ry = self::ranks($y);
        $mx = array_sum($rx) / $n; $my = array_sum($ry) / $n; $sxy = 0; $sxx = 0; $syy = 0;
        for ($i = 0; $i < $n; $i++) { $sxy += ($rx[$i] - $mx) * ($ry[$i] - $my); $sxx += ($rx[$i] - $mx) ** 2; $syy += ($ry[$i] - $my) ** 2; }
        return $sxx > 0 && $syy > 0 ? $sxy / sqrt($sxx * $syy) : 0.0;
    }

    public static function median(array $a): float
    {
        if (!$a) return 0.0;
        sort($a); $n = count($a);
        return $n % 2 ? (float)$a[intdiv($n, 2)] : ($a[$n / 2 - 1] + $a[$n / 2]) / 2;
    }

    /** Średnia mapa nocy 80x45 z do 7 nocy przed `night` (do porównania "dziś vs zwykle"). */
    public static function avgHeat(string $night): ?array
    {
        $files = glob(SleepNights::dir() . '/noc_*.json') ?: []; sort($files);
        $prev = array_values(array_filter($files, static fn($f) => substr(basename($f), 4, 10) < $night));
        $prev = array_slice($prev, -7);
        $sum = null; $n = 0;
        foreach ($prev as $f) {
            $d = json_decode((string)file_get_contents($f), true);
            $h = $d['heat']['night80']['data'] ?? null;
            if (!is_array($h) || count($h) !== 3600) continue;
            if ($sum === null) $sum = array_fill(0, 3600, 0);
            foreach ($h as $i => $v) $sum[$i] += (int)$v;
            $n++;
        }
        if (!$n) return null;
        return ['w' => 80, 'h' => 45, 'n' => $n, 'data' => array_map(static fn($v) => (int)round($v / $n), $sum)];
    }
}
