<?php
/* ============================================================================
   KANAŁ NA ŻYWO t620 → strona → urządzenie (5.12.0)

   zapisywacz.py na t620 co minutę w godzinach pracy kamery (a poza nimi co 15 min samo „żyję”) wysyła
   POST /api/live: ruch, dźwięk i obecność dziecka w każdej minucie TRWAJĄCEJ nocy. Zawsze cała noc od początku okna,
   więc zgubiona wiadomość niczego nie psuje. Stan liczy ten sam rdzeń co dla nocy zakończonej (NightCore).

   Pliki w data/noce: live.json (ostatnia wiadomość), live_state.json (wynik).
   ============================================================================ */
declare(strict_types=1);

final class Live
{
    const MAX_BYTES = 65536;
    const STALE_S = 600;            // brak wiadomości albo obrazu przez 10 min = alarm i powrót do szacunków
    const OFF_S = 3 * 86400;        // cisza dłuższa niż 3 dni = kanał wyłączony, bez alarmu
    const CRY_S = 600;              // płacz pokazujemy do 10 min po końcu
    const SOON_HOLD_MIN = 45;       // zapowiedź pobudki utrzymuje się do 45 min

    private static function rawFile(): string { return SleepNights::dir() . '/live.json'; }
    private static function stateFile(): string { return SleepNights::dir() . '/live_state.json'; }
    private static function read(string $f): ?array
    {
        if (!is_file($f)) return null;
        $d = json_decode((string)@file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }

    /** Przyjmuje wiadomość z t620. Zwraca [kod, odpowiedź]. */
    public static function receive(string $raw, array $entries, int $now): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES) return [400, ['message' => 'Pusta albo za duża wiadomość.']];
        $d = json_decode($raw, true);
        if (!is_array($d) || (int)($d['v'] ?? 0) !== 1) return [400, ['message' => 'To nie jest wiadomość kanału na żywo.']];
        $hm = static fn($v) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$v) ? (string)$v : null;
        $m = ['rx' => $now, 'ts' => (int)($d['ts'] ?? 0), 'idle' => !empty($d['idle']), 'as' => $hm($d['as'] ?? ''), 'ae' => $hm($d['ae'] ?? ''),
              'frameAge' => max(0, min(864000, (int)($d['frameAge'] ?? 0))), 'tg' => !empty($d['tg'])];
        if ($m['as'] === null || $m['ae'] === null) return [400, ['message' => 'Brak godzin pracy kamery.']];
        if (!$m['idle']) {
            $c = $d['c'] ?? null; $ws = (int)($d['ws'] ?? 0); $we = (int)($d['we'] ?? 0);
            if (!is_array($c) || count($c) > 1440 || $we - $ws < 3600 || $we - $ws > 86400 || abs($now - $ws) > 2 * 86400) return [400, ['message' => 'Niepoprawne minuty nocy.']];
            $n = count($c);
            $ints = static fn($a, int $lo, int $hi): array => array_map(static fn($v) => max($lo, min($hi, (int)$v)), array_slice(array_values((array)$a), 0, $n));
            $str = static fn($s, string $set): string => substr((string)preg_replace('/[^' . $set . ']/', '?', (string)$s), 0, $n);
            $m += ['night' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($d['night'] ?? '')) ? (string)$d['night'] : date('Y-m-d', $ws),
                   'ws' => $ws, 'we' => $we, 'c' => $ints($c, -1, 600), 'lv' => $ints($d['lv'] ?? [], -1, 120),
                   'cls' => $str($d['cls'] ?? '', '0-4'), 'pos' => $str($d['pos'] ?? '', '01'),
                   'par' => self::parMinutes($d['par'] ?? [], $n),
                   'cry' => array_slice(array_values(array_filter(array_map(static fn($x) => is_array($x) ? [(int)($x[0] ?? 0), (int)($x[1] ?? 0)] : null, (array)($d['cry'] ?? [])))), -20)];
        }
        $dir = SleepNights::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return [500, ['message' => 'Nie można utworzyć katalogu na noce.']];
        $st = self::compute($m, $entries, $now, self::read(self::stateFile()));
        if (!CsvRepository::atomicWrite(self::rawFile(), (string)json_encode($m)) || !CsvRepository::atomicWrite(self::stateFile(), (string)json_encode($st, JSON_UNESCAPED_UNICODE))) {
            return [500, ['message' => 'Nie udało się zapisać stanu na żywo.']];
        }
        return [200, ['ok' => true, 'state' => $st['state']]];
    }

    /** Minuty z rodzicem: [[minuta, ile przedziałów po 5 s]]; starsze skrypty t620 wysyłały same numery minut. */
    private static function parMinutes($a, int $n): array
    {
        $o = [];
        foreach (array_slice((array)$a, 0, 1440) as $v) { [$i, $k] = is_array($v) ? [(int)($v[0] ?? -1), (int)($v[1] ?? 0)] : [(int)$v, 3]; if ($i >= 0 && $i < $n) $o[$i] = max(1, min(12, $k)); }
        ksort($o);
        return array_map(static fn($i, $k) => [$i, $k], array_keys($o), $o);
    }
    private static function parMap(array $p): ?array
    {
        $o = []; foreach ($p as $v) if (is_array($v)) $o[$v[0]] = $v[1]; else $o[$v] = true;
        return $o ?: null;
    }

    /** Stan z jednej wiadomości. $old = poprzedni stan (trzyma zapowiedź pobudki). */
    public static function compute(array $m, array $entries, int $now, ?array $old = null): array
    {
        $o = ['rx' => $m['rx'], 'state' => 'poza-oknem', 'since' => null, 'night' => $m['night'] ?? null, 'placed' => null, 'segs' => [], 'calmMin' => null,
              'usual' => null, 'soon' => null, 'cry' => null, 'as' => $m['as'], 'ae' => $m['ae'], 'frameAge' => $m['frameAge'], 'tg' => $m['tg'], 'idle' => $m['idle']];
        if ($m['idle'] || empty($m['c'])) return $o;
        $ws = $m['ws']; $c = $m['c']; $n = count($c); $at = static fn(int $i) => $ws + 60 * $i;
        $diary = SleepAnalysis::diaryRows($entries, $ws - 15 * 86400, $m['we'] + 7200);
        $feeds = [];
        foreach ($diary as $r) if (SleepAnalysis::isFeed($r[1])) $feeds[intdiv($r[0], 60) * 60] = true;
        $feeds = array_keys($feeds); sort($feeds);
        $core = NightCore::run(['ws' => $ws, 'c' => $c, 'cls' => array_map('intval', $m['cls'] !== '' ? str_split($m['cls']) : []),
            'feeds' => array_values(array_filter($feeds, static fn($t) => $t >= $ws - 7200 && $t <= $now)),
            'par' => self::parMap($m['par']), 'pos' => $m['pos'] !== '' ? str_pad($m['pos'], $n, '?') : null, 'last' => $n, 'live' => true]);

        $o['state'] = 'przed'; $o['since'] = null;
        if ($core['placed'] !== null) {
            $o['placed'] = $at($core['placed']); $s = $core['state']; $away = $core['away'] ? $core['away'][count($core['away']) - 1] : null;
            $wk = $core['wakes'] ? $core['wakes'][count($core['wakes']) - 1] : null;
            if ($core['morning'] !== null) { $o['state'] = 'poza'; $o['since'] = $at($core['morning']); }
            elseif ($away !== null && $away[1] === null) { $o['state'] = 'poza'; $o['since'] = $at($away[0]); }
            elseif ($core['settled'] === null) { $o['state'] = 'zasypia'; $o['since'] = $o['placed']; }
            elseif ($wk !== null && $wk[1] >= $n - 3) { $o['state'] = 'czuwa'; $o['since'] = $at($wk[0]); }
            else {
                $o['state'] = 'spi';
                $o['since'] = $at(max($core['sleepFrom'], $wk[1] ?? 0, $away !== null ? $away[1] : 0));
            }
            $o = self::byCrib($o, $m['pos'], $core['placed'], $n, $at);
            if ($o['placed'] === null) return $o;
            // odcinki snu trwającej nocy (jak SleepStats::camNight)
            $run = null; $end = $core['sleepTo'];
            for ($i = $core['sleepFrom']; $i <= $end; $i++) {
                $z = $i < $end && ($s[$i] === 's' || $s[$i] === 'n' || $s[$i] === '-');
                if ($z) { $run ??= $i; continue; }
                if ($run !== null) { if ($i - $run >= 5) $o['segs'][] = [$at($run), $at($i)]; $run = null; }
            }
            if ($o['state'] === 'poza') foreach ($o['segs'] as $k => $sg) {          // wyjęcie zauważone po „jest / nie ma”
                if ($sg[0] >= $o['since']) unset($o['segs'][$k]); elseif ($sg[1] > $o['since']) $o['segs'][$k][1] = $o['since'];
            }
            $o['segs'] = array_values($o['segs']);
            if ($o['state'] === 'spi') { $q = 0; for ($i = $n - 1; $i >= 0 && ($s[$i] === 's' || $s[$i] === '-'); $i--) $q++; $o['calmMin'] = $q; }
        }

        // ---- zwykła pora pierwszego nocnego karmienia (mediana 7 nocy z dziennika) i zapowiedź pobudki
        $base = strtotime($m['night'] . ' 00:00'); $u = [];
        for ($k = 1; $k <= 14 && count($u) < 7; $k++) {
            $b = strtotime($m['night'] . " 00:00 -$k day"); $f = SleepStats::nightGaps(array_values(array_filter($feeds, static fn($t) => $t >= $b && $t <= $b + 129600)), $b)['first'];
            if ($f !== null) $u[] = ($f - $b) / 60;
        }
        if (count($u) >= 4) {
            $us = (int)round(SleepStats::median($u)); $o['usual'] = $base + 60 * $us;
            $fed = false; foreach ($feeds as $t) if ($t >= $base + 22 * 3600 && $t <= $now) $fed = true;
            foreach ($core['away'] as $a) if ($at($a[0]) >= $base + 22 * 3600) $fed = true;
            if (!$fed && $o['state'] === 'spi' && $at($n) >= $base + 22 * 3600) {
                if (!empty($old['soon']) && ($old['night'] ?? '') === $o['night'] && $now - $old['soon'] < self::SOON_HOLD_MIN * 60) $o['soon'] = $old['soon'];
                elseif (self::wakeChance($c, $m['lv'], $n, ($at($n) - $o['usual']) / 3600) >= 0.5) $o['soon'] = $now;
            }
        }
        foreach ($m['cry'] as [$a, $b]) if ($now - $b <= self::CRY_S && $o['state'] !== 'poza' && $o['state'] !== 'przed') {
            $o['cry'] = $o['cry'] !== null && $a - $o['cry'][1] <= 180 ? [$o['cry'][0], $b] : [$a, $b];
        }
        return $o;
    }

    /** Poprawka stanu tym, co widzi t620 („dziecko jest / nie ma” co minutę): sam ruch nie odróżnia od razu spokojnego snu
     *  od pustego łóżeczka. „Jest” liczy się tylko wtedy, gdy tej nocy było też „nie ma” (czyli próg działa). */
    private static function byCrib(array $o, string $pos, int $placed, int $n, callable $at): array
    {
        $last = []; for ($i = min($n, strlen($pos)) - 1; $i >= max(0, $n - 12) && count($last) < 6; $i--) if ($pos[$i] !== '?') $last[] = $pos[$i];
        if (count($last) < 4) return $o;
        $zero = count(array_keys($last, '0', true));
        if ($zero >= count($last) - 1 && $last[0] === '0' && $o['state'] !== 'poza') {
            $b = $n - 1; for ($i = $n - 1; $i > $placed && $pos[$i] !== '1'; $i--) if ($pos[$i] === '0') $b = $i;
            if (substr_count(substr($pos, $placed, max(0, $b - $placed)), '1') < 5) { $o['state'] = 'przed'; $o['since'] = null; $o['placed'] = null; $o['segs'] = []; }   // to jeszcze nie było położenie
            else { $o['state'] = 'poza'; $o['since'] = $at($b); }
        }
        return $o;
    }

    /**
     * Szansa, że w ciągu ok. 30 min zacznie się pierwsze nocne karmienie. Regresja logistyczna z 52 prawdziwych nocy
     * (listopad–grudzień 2026): ruch i głośność z 10 min oraz odległość od zwykłej pory (h). Sprawdzian krzyżowy po nocach
     * przy progu 0,5: trafne 77% zapowiedzi, zapowiedziane 48 z 52 nocy, zwykle 15 min wcześniej.
     */
    public static function wakeChance(array $c, array $lv, int $n, float $hours): float
    {
        $m = 0; $l = 0;
        for ($i = max(0, $n - 10); $i < $n; $i++) { $m += max(0, $c[$i]); $l += max(0, $lv[$i] ?? 0); }
        return 1 / (1 + exp(-(1.3397 * $m / 10 / 30 + 1.0942 * $l / 10 / 10 + 1.0986 * $hours - 1.672)));
    }

    /** Alarm braku danych (16): ['kind' => 't620'|'kamera', 'since' => ts] albo null. */
    public static function alarm(?array $s, int $now): ?array
    {
        if ($s === null || $now - $s['rx'] > self::OFF_S) return null;
        $min = static fn(string $h) => (int)substr($h, 0, 2) * 60 + (int)substr($h, 3, 2);
        $a = $min($s['as']); $e = $min($s['ae']); $m = (int)date('G', $now) * 60 + (int)date('i', $now);
        $in = ($m - $a + 1440) % 1440; $len = ($e - $a + 1440) % 1440 ?: 1440;
        if ($in >= $len || $in < 15) return null;                      // poza oknem i pierwsze 15 min po starcie kamery
        $start = $now - $in * 60;
        if ($now - $s['rx'] > self::STALE_S) return ['kind' => 't620', 'since' => max($start, (int)$s['rx'])];
        if (!$s['idle'] && $s['frameAge'] + ($now - $s['rx']) > self::STALE_S) return ['kind' => 'kamera', 'since' => max($start, (int)$s['rx'] - $s['frameAge'])];
        return null;
    }

    /** Stan do pokazania na stronie i urządzeniu; null = kanał nie działa (starsze skrypty na t620 albo wyłączony). */
    public static function view(int $now): ?array
    {
        $s = self::read(self::stateFile());
        if ($s === null || !isset($s['rx']) || $now - $s['rx'] > self::OFF_S) return null;
        $al = self::alarm($s, $now); $fresh = $al === null && $now - $s['rx'] <= self::STALE_S && !$s['idle'];
        return ['state' => $fresh ? $s['state'] : ($al !== null ? 'brak-danych' : 'poza-oknem'), 'since' => $fresh ? $s['since'] : null, 'night' => $s['night'],
                'placedAt' => $fresh ? $s['placed'] : null, 'calmMin' => $fresh ? $s['calmMin'] : null, 'usual' => $fresh ? $s['usual'] : null,
                'soon' => $fresh ? $s['soon'] : null, 'cry' => $fresh ? $s['cry'] : null, 'alarm' => $al, 'tg' => $s['tg'], 'at' => $s['rx'], 'window' => [$s['as'], $s['ae']]];
    }

    /** Trwająca noc dla Domain::sleepSessions; null, gdy brak świeżych danych albo dziecko jeszcze nie leży. */
    public static function night(int $now): ?array
    {
        $s = self::read(self::stateFile());
        if ($s === null || empty($s['placed']) || $s['idle'] || $now - $s['rx'] > self::STALE_S || self::alarm($s, $now) !== null) return null;
        if (is_file(SleepNights::dir() . '/noc_' . $s['night'] . '.json')) return null;      // noc już zamknięta i przysłana
        $segs = $s['segs']; $open = $s['state'] === 'spi' && $segs;
        if ($open) $segs[count($segs) - 1][1] = intdiv($now, 60) * 60;
        return ['night' => $s['night'], 'placed' => $s['placed'], 'end' => intdiv($now, 60) * 60, 'known' => true, 'segs' => $segs, 'open' => (bool)$open];
    }

    /** Pola dla urządzenia (firmware 5.8.0): camLive = trwająca noc „położenie,koniec,śpi 0/1,od-do|od-do” i płaski obiekt live
     *  (st: 0 nic, 1 śpi, 2 czuwa, 3 zasypia, 4 poza łóżeczkiem, 5 przed położeniem, 6 brak danych; czasy w minutach od 1970). */
    public static function device(int $now): array
    {
        $v = self::view($now);
        if ($v === null) return ['camLive' => '', 'live' => null];
        $n = self::night($now); $q = static fn($t) => $t ? intdiv((int)$t, 60) : 0;
        $al = $v['alarm'];
        return [
            'camLive' => $n === null ? '' : $q($n['placed']) . ',' . $q($n['end']) . ',' . ($n['open'] ? 1 : 0) . ','
                . implode('|', array_map(static fn($x) => $q($x[0]) . '-' . $q($x[1]), $n['segs'])),
            'live' => ['st' => ['spi' => 1, 'czuwa' => 2, 'zasypia' => 3, 'poza' => 4, 'przed' => 5, 'brak-danych' => 6][$v['state']] ?? 0,
                       'since' => $q($v['since']), 'soon' => $q($v['soon']), 'usual' => $v['usual'] ? date('H:i', $v['usual']) : '',
                       'cry' => $v['cry'] ? $q($v['cry'][0]) : 0, 'alarm' => $al === null ? 0 : ($al['kind'] === 't620' ? 2 : 1), 'alarmAt' => $al === null ? 0 : $q($al['since']),
                       'tg' => $v['tg'] ? 1 : 0],
        ];
    }

    /** Znacznik do /api/revision: zmienia się tylko, gdy zmienia się stan (a nie co minutę). */
    public static function stamp(int $now): string
    {
        $s = self::read(self::stateFile());
        if ($s === null || !isset($s['rx'])) return '-';
        $v = self::view($now);
        return $v === null ? '-' : implode('|', [$v['state'], $v['since'] ?? 0, $v['soon'] ? 1 : 0, $v['cry'] ? $v['cry'][0] : 0, $v['alarm'] ? $v['alarm']['kind'] . $v['alarm']['since'] : 0]);
    }
}
