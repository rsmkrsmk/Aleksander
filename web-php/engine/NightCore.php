<?php
/* ============================================================================
   NOC MINUTA PO MINUCIE (5.12.0) — wspólny rdzeń dla zakończonej nocy (SleepAnalysis) i dla nocy, która trwa (Live).

   Wejście: ruch w każdej minucie (klatki z ruchem 0–120, -1 = brak danych), klasa dźwięku, karmienia z dziennika,
   a z t620, gdy są: minuty z rodzicem przy łóżeczku, „dziecko jest / nie ma” co minutę i puste bloki.
   Wyjście: położenie, zaśnięcie, wyjęcia z łóżeczka, poranna pobudka, czuwanie i stan każdej minuty.

   Zasady dobrane na 58 prawdziwych nocach (2.11–30.12.2026) i porównane z karmieniami z dziennika:
   - ślad wyjęcia z łóżeczka to silny ruch, potem co najmniej kilka minut zera i znowu silny ruch; sam ślad musi trwać
     co najmniej 14 min, krótszy liczy się tylko z potwierdzeniem (dziennik, t620),
   - poruszanie się przez sen to nadal sen; czuwanie to ciąg minut, w którym dziecko rusza się prawie bez przerwy.
   ============================================================================ */
declare(strict_types=1);

final class NightCore
{
    const T = [
        'zero' => 2,             // „zero”: <= 2 klatki (z 120 w minucie)
        'blipC' => 25, 'blipMin' => 3, 'blipSum' => 40,   // cień albo rodzic obok pustego łóżeczka: do 3 słabych minut nie przerywa zera
        'gapMax' => 5,           // dłuższa przerwa w danych kończy przedział zera
        'preStrong' => 50,       // przed wyjęciem: w ostatnich 6 minutach z danymi był ruch >= 50 ...
        'preDiary' => 25,        // ... a gdy jest karmienie w dzienniku: >= 25
        'awayAlone' => 14,       // wyjęcie rozpoznane z samego śladu: >= 14 min zera ...
        'awayBack' => 80,        // ... i powrót z ruchem >= 80 w ciągu 4 min
        'awayDiary' => 5,        // z karmieniem w dzienniku: >= 5 min
        'awayT620' => 4,         // t620 widzi puste łóżeczko: >= 4 min
        'awayPar' => 12,         // rodzic przy łóżeczku przy wyjęciu i przy odłożeniu, bez wpisu w dzienniku: >= 12 min
        'parOne' => 3, 'parBoth' => 6,           // „rodzic” liczony w przedziałach po 5 s: 1-2 to zwykle samo dziecko; razem z obu stron >= 6
        'fillAfter' => 40,
        'liveWait' => 90,       // noc trwa: na „cichy wieczór” czekamy 90 min od karmienia
        'awayJoin' => 5,         // dwa wyjęcia w odstępie do 5 min to jedno
        'feedBefore' => 13, 'feedAfter' => 35,   // karmienie w dzienniku: od 13 min przed wyjęciem do 35 min po nim
        'goneMin' => 90,         // koniec nocy: po silnym ruchu >= 90 min zera albo zero do końca okna z karmieniem
        'goneDiary' => 25,
        'placeUntil' => 300,     // położenia szukamy do 5 h od początku okna (18:30 -> 23:30)
        'placeSum' => 130, 'placeC' => 20,       // położenie: 5 minut z łącznym ruchem >= 130 klatek
        'placeChain' => 60,      // wieczorne ruchy oddzielone o ponad 60 min to już noc, nie kładzenie
        'settleWin' => 10, 'settleC' => 12, 'settleMax' => 2, 'settleBig' => 40,   // uspokojenie: 10 min, w tym najwyżej 2 z ruchem
        'activeLimitMin' => 60, 'activePct' => 80,   // godzina prawie ciągłego ruchu = nie da się oszacować
        'wakeC' => 50, 'wakeWin' => 5, 'wakeNeed' => 4, 'wakeGap' => 5,            // czuwanie: 4 z 5 minut z ruchem >= 50
        'cryC' => 20,            // minuta z płaczem i ruchem >= 20 też liczy się jako czuwanie
        'quietC' => 1, 'twitch' => 3,                // spokój: <= 1 klatka; pojedyncze drgnięcie nie przerywa
        'parentMaxPct' => 20,    // gdy „rodzic” jest w > 20% minut nocy, ten sygnał jest niewiarygodny
    ];

    /** @param array $in ws, n, c, cls, feeds, par (?array minuta=>ile przedziałów 5 s z rodzicem albo true), pos (?string), empty ([[od,do]] minuty), last (ostatnia znana minuta+1), live */
    public static function run(array $in): array
    {
        $T = self::T; $ws = (int)$in['ws']; $c = $in['c']; $n = count($c);
        $last = min($n, (int)($in['last'] ?? $n)); $live = !empty($in['live']);
        $cls = $in['cls'] ?? []; $feeds = $in['feeds'] ?? [];
        $fm = []; foreach ($feeds as $t) { $m = intdiv($t - $ws, 60); if ($m >= -60 && $m < $n + 60) $fm[] = $m; }
        sort($fm);
        $have = 0; for ($i = 0; $i < $last; $i++) if ($c[$i] >= 0) $have++;

        // sygnały z t620 tylko wtedy, gdy są wiarygodne
        $par = $in['par'] ?? null;
        if ($par !== null) $par = array_map(static fn($v) => $v === true ? $T['parOne'] : (int)$v, $par);   // minuta => liczba przedziałów po 5 s
        if ($par !== null && (!$par || count($par) > $T['parentMaxPct'] / 100 * max(1, $have))) $par = null;
        $pos = $in['pos'] ?? null;
        if ($pos !== null && (strlen($pos) < $last || substr_count($pos, '1') < 60)) $pos = null;
        $gone = array_fill(0, $n, false);                // t620: łóżeczko puste
        if ($pos !== null) for ($i = 0; $i < $last; $i++) if ($pos[$i] === '0') $gone[$i] = true;
        foreach ($in['empty'] ?? [] as [$a, $b]) for ($i = max(0, $a); $i <= min($n - 1, $b); $i++) $gone[$i] = true;

        $maxIn = static function (int $a, int $b) use ($c, $n): int { $m = 0; for ($i = max(0, $a); $i < min($n, $b); $i++) if ($c[$i] > $m) $m = $c[$i]; return $m; };
        $parSum = static function (int $a, int $b) use ($par): int { $s = 0; if ($par !== null) for ($i = $a; $i <= $b; $i++) $s += $par[$i] ?? 0; return $s; };

        // ---- przedziały zera po silnym ruchu
        $pre = static function (int $i) use ($c): int {      // najsilniejszy ruch w ostatnich 6 minutach z danymi
            $m = 0; $k = 0; for ($j = $i - 1; $j >= max(0, $i - 10) && $k < 6; $j--) if ($c[$j] >= 0) { $m = max($m, $c[$j]); $k++; }
            return $m;
        };
        $zeros = [];
        for ($i = 1; $i < $last; $i++) {
            if ($c[$i] < 0 || $c[$i] >= $T['zero'] || $pre($i) < $T['preDiary']) continue;
            $j = $i; $miss = 0; $cut = false; $stop = $i;
            while ($j < $last) {
                if ($c[$j] < 0) { if (++$miss > $T['gapMax']) { $cut = true; break; } $j++; continue; }
                $miss = 0;
                if ($c[$j] <= $T['zero']) { $j++; $stop = $j; continue; }
                $k = $j; $sum = 0;                              // słabe minuty, po których znowu jest zero
                while ($k < $last && $k - $j < $T['blipMin'] && $c[$k] > $T['zero'] && $c[$k] <= $T['blipC']) $sum += $c[$k++];
                $z = 0; for ($q = $k; $q < min($last, $k + 5); $q++) if ($c[$q] >= 0 && $c[$q] <= $T['zero']) $z++;
                if ($k > $j && $sum <= $T['blipSum'] && ($z >= 4 || ($k + 5 > $last && $z >= $last - $k))) { $j = $k; continue; }
                break;
            }
            $tail = $j >= $last; $b = $tail ? $last : $stop;
            $zeros[] = [$i, $b, $cut ? 0 : $maxIn($b, $b + 4), $tail, $pre($i) >= $T['preStrong'], $cut];
            $i = max($i, $j - 1);
        }

        // ---- wieczorne położenie: początek głównego wieczornego ruchu
        $runs = []; $lim = min($last, $T['placeUntil']);
        for ($i = 0; $i < $lim; $i++) {
            if ($c[$i] < $T['placeC']) continue;
            $sum = 0; for ($j = $i; $j < min($last, $i + 5); $j++) $sum += max(0, $c[$j]);
            if ($sum < $T['placeSum']) continue;
            $e = $i; for ($j = $i + 1; $j < min($last, $e + 5); $j++) if ($c[$j] >= $T['placeC']) $e = $j;
            $runs[] = [$i, $e]; $i = $e;
        }
        $place = null; $src = 'wykryte';
        // Wieczorem bywa kilka takich ruchów (przewijanie, sprawdzanie łóżeczka); położenie to pierwszy, chyba że późniejszy jest wyraźnie (1,5×) silniejszy
        $bestE = 0; $prevE = null;
        foreach ($runs as [$a, $e]) {
            if ($prevE !== null && $a - $prevE > $T['placeChain']) break;
            $en = 0; for ($i = $a; $i <= $e; $i++) $en += max(0, $c[$i]);
            $k = 0; $z = 0; for ($i = $e + 1; $i <= min($last - 1, $e + 10); $i++) { $k++; if ($gone[$i]) $z++; }
            if ($k && $z >= 0.6 * $k) $en = intdiv($en, 4);                       // t620: po tym ruchu łóżeczko jest puste
            if ($place === null || $en > 1.5 * $bestE) { $place = $a; $bestE = $en; }
            $prevE = $e;
        }
        // t620 widzi, kiedy puste łóżeczko się zapełnia: ostatni odcinek „nie ma” (>= 5 min), po którym przy łóżeczku był rodzic i jest ruch
        if ($pos !== null && $par !== null && $place !== null) {
            for ($e = min($lim, $last, $place + $T['fillAfter'] + 1) - 1; $e > 5; $e--) {
                if ($gone[$e] || !$gone[$e - 1]) continue;
                $z = $e - 1; while ($z > 0 && $gone[$z - 1]) $z--;
                if ($e - $z < 5) continue;
                if ($z <= $place + 20 && $parSum($e - 3, $e + 3) >= $T['parOne'] && $maxIn($e - 3, $e + 5) >= $T['settleC']) {
                    for ($i = max(0, $e - 3); $i <= $e + 4; $i++) if (($c[$i] ?? 0) >= $T['settleC'] || isset($par[$i])) { $place = $i; $src = 't620'; break; }
                }
                break;
            }
        }
        $f = null; foreach ($fm as $m) if ($m <= $lim) $f = $m;
        if (isset($in['placed'])) { $place = (int)$in['placed']; $src = 'stałe'; }
        elseif (($place === null || ($f !== null && $place - $f > 100)) && (!$live || $last - ($f ?? 0) > $T['liveWait'])) {   // cichy wieczór albo przerwa w danych: pierwszy ruch po wieczornym karmieniu
            for ($i = max(0, ($f ?? 0) + 5); $i < $lim; $i++) if ($c[$i] >= $T['settleC']) { $place = $i; $src = $f !== null ? 'dziennik' : 'ruch'; break; }
        }

        $res = ['placed' => $place, 'src' => $src, 'settled' => null, 'status' => $place === null ? 'brak' : 'niepewne', 'away' => [], 'morning' => null,
                'sleepFrom' => null, 'sleepTo' => null, 'wakes' => [], 'state' => str_repeat('.', $n), 'parentOk' => $par !== null, 'posOk' => $pos !== null];
        if ($place === null) return $res;

        // ---- uspokojenie
        for ($k = isset($in['placed']) ? $place : $place + 1; $k + $T['settleWin'] <= $last; $k++) {
            if ($k - $place > $T['activeLimitMin'] - $T['settleWin']) {
                $act = 0; $hv = 0;
                for ($i = $place; $i < min($last, $place + $T['activeLimitMin']); $i++) { if ($c[$i] < 0) continue; $hv++; if ($c[$i] >= $T['settleC']) $act++; }
                if ($hv >= 30 && $act >= $T['activePct'] / 100 * $hv) { $res['status'] = 'aktywny'; break; }
            }
            if ($k - $place > 150) break;
            $a = 0; $ok = true; $hv = 0;
            for ($i = $k; $i < $k + $T['settleWin']; $i++) {
                if ($c[$i] < 0) continue;
                $hv++; if ($c[$i] >= $T['settleBig']) { $ok = false; break; }
                if ($c[$i] >= $T['settleC']) $a++;
            }
            if ($ok && $hv >= 6 && $a <= $T['settleMax']) { $res['settled'] = $k; $res['status'] = 'ok'; break; }
        }
        $s0 = $res['settled'] ?? min($last, $place + 30);

        // ---- wyjęcia z łóżeczka i poranna pobudka
        $away = []; $used = [];
        foreach ($zeros as [$a, $b, $post, $tail, $strong, $cut]) {
            if ($a <= $place + 5) continue;
            $L = $b - $a; $g = 0; for ($i = $a; $i < $b; $i++) if ($gone[$i]) $g++;
            $feed = null;
            foreach ($fm as $m) if ($m >= $place + 3 && $m >= $a - $T['feedBefore'] && $m <= min($b, $a + $T['feedAfter']) + 5 && !isset($used[$m])) { $feed = $m; break; }
            // t620: puste łóżeczko albo rodzic przy wyjęciu i przy odłożeniu. Gdy dane o rodzicu są, a nikogo nie było, to dziecko po prostu spało spokojnie
            $emp = $g >= max(2, 0.4 * $L); $p1 = $parSum($a - 4, $a + 1); $p2 = $tail || $cut ? 0 : $parSum($b - 1, $b + 4);
            $both = $p1 >= $T['parOne'] && ($p2 >= $T['parOne'] || $tail || $cut); $some = $p1 + $p2 >= ($tail || $cut ? $T['parOne'] : $T['parBoth']);
            $t620 = $emp || $both || ($some && $feed !== null);
            if ($par !== null && !$t620) continue;
            if (!$strong && $feed === null) continue;
            $late = $a - $s0 >= 240;
            if ($late && $tail && ($L >= $T['goneMin'] || (($live ? $emp || ($feed !== null && $some) : $feed !== null || $t620) && $L >= $T['goneDiary']))) { $res['morning'] = $a; break; }
            if ($tail || $cut) {   // noc trwa albo urwały się dane: wyjęcie bez powrotu tylko z potwierdzeniem
                if (($feed !== null && $L >= $T['awayDiary']) || ($emp && $L >= $T['awayT620'])) { $away[] = [$a, $cut ? $b : null, $feed, $t620]; if ($feed !== null) $used[$feed] = 1; }
                continue;
            }
            $ok = ($par === null && $L >= $T['awayAlone'] && $post >= $T['awayBack'])
               || ($feed !== null && $L >= $T['awayDiary'] && $post >= 40)
               || ($feed !== null && $L >= 12)
               || ($emp && $L >= $T['awayT620']) || ($both && $L >= $T['awayPar']);
            if (!$ok) continue;
            if ($feed !== null) $used[$feed] = 1;
            $k = count($away) - 1;
            if ($k >= 0 && $away[$k][1] !== null && $a - $away[$k][1] <= $T['awayJoin']) { $away[$k][1] = $b; $away[$k][2] ??= $feed; $away[$k][3] = $away[$k][3] || $t620; }
            else $away[] = [$a, $b, $feed, $t620];
        }
        // dziecko nie spało przed pierwszym uspokojeniem: krótkie wyjęcie zaraz po położeniu przesuwa zasypianie
        $end = $res['morning'] ?? $last;
        $res['away'] = $away;

        // ---- stan każdej minuty
        $st = array_fill(0, $n, '.');
        for ($i = $place; $i < $end; $i++) $st[$i] = $c[$i] < 0 ? '-' : ($i < $s0 ? 'z' : ($c[$i] <= $T['quietC'] ? 's' : 'n'));
        for ($i = $s0; $i < $end; $i++) if ($st[$i] === 'n') {      // pojedyncze drgnięcie w spokoju
            $ok = true; for ($k = 1; $k <= $T['twitch'] && $ok; $k++) $ok = $c[$i - $k] <= $T['quietC'] && $c[$i - $k] >= 0 && ($c[$i + $k] ?? 99) <= $T['quietC'] && ($c[$i + $k] ?? -1) >= 0;
            if ($ok) $st[$i] = 's';
        }
        foreach ($away as [$a, $b]) for ($i = $a; $i < min($end, $b ?? $end); $i++) $st[$i] = 'o';
        $hot = static fn(int $i): bool => $c[$i] >= $T['wakeC'] || (($cls[$i] ?? 0) === 3 && $c[$i] >= $T['cryC']);
        $w = [];
        for ($i = $s0; $i + $T['wakeWin'] <= $end; $i++) {
            $k = 0; $bad = false;
            for ($j = $i; $j < $i + $T['wakeWin']; $j++) { if ($st[$j] === 'o' || $st[$j] === '-') { $bad = true; break; } if ($hot($j)) $k++; }
            if (!$bad && $k >= $T['wakeNeed']) for ($j = $i; $j < $i + $T['wakeWin']; $j++) $w[$j] = true;
        }
        ksort($w); $wakes = []; $cur = null;
        foreach (array_keys($w) as $i) {
            if ($cur !== null && $i - $cur[1] <= $T['wakeGap'] && strpos(implode('', array_slice($st, $cur[1], $i - $cur[1])), 'o') === false) $cur[1] = $i;
            else { if ($cur !== null) $wakes[] = $cur; $cur = [$i, $i]; }
        }
        if ($cur !== null) $wakes[] = $cur;
        foreach ($wakes as [$a, $b]) {
            for ($i = $a; $i <= $b; $i++) $st[$i] = 'w';
            // co zakończyło czuwanie: karmienie (zaraz potem poza łóżeczkiem), rodzic przy łóżeczku albo dziecko samo
            $kind = $par !== null ? 'samo' : null; $react = null;
            foreach ($away as [$x]) if ($x >= $a && $x - $b <= 6) { $kind = 'karmienie'; $react = max(0, $x - $a); }
            if ($kind !== 'karmienie' && $par !== null) for ($i = $a; $i <= $b + 3; $i++) if ($parSum($i, $i + 1) >= $T['parOne']) { $kind = 'rodzic'; $react = $i - $a; break; }
            if ($live && $b >= $last - 3 && $kind === 'samo') $kind = null;       // jeszcze trwa
            $res['wakes'][] = [$a, $b + 1, $kind, $react];
        }
        $res['sleepFrom'] = $s0; $res['sleepTo'] = $end; $res['state'] = implode('', $st);
        return $res;
    }
}
