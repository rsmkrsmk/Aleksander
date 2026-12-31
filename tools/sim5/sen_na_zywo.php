<?php // sen_na_zywo.php KATALOG(z noce/) DZIENNIK.csv NOC PLIK_JSON : noc odtwarzana minuta po minucie jako trwajaca (Live), wydruk jak sen_porownanie.php
define('PANEL_DATA_DIR', $argv[1]); require __DIR__ . '/../../web-php/engine/bootstrap.php';
$e = (new CsvRepository($argv[2]))->allEntries(); $d = json_decode(file_get_contents($argv[1] . '/pelne/noc_' . $argv[3] . '.json'), true);
$ws = $d['window']['start_ts']; $c = [];
foreach (array_chunk($d['feat']['c'], 12) as $x) { $h = array_filter($x, fn($v) => $v >= 0); $c[] = $h ? array_sum($h) : -1; }
$lv = $d['audio']['level_1min'] ?? []; $cls = implode('', array_map(fn($v) => $v < 0 ? '?' : $v, $d['audio']['class_1min'] ?? []));
$p = $d['position']['baby_1min'] ?? ''; if (is_array($p)) $p = implode('', array_map(fn($v) => $v < 0 ? '?' : $v, $p));   // dane t620, gdy sa w pliku nocy
$pc = []; foreach ($d['parent'] ?? [] as $t) { $i = intdiv($t - $ws, 60); $pc[$i] = ($pc[$i] ?? 0) + 1; } $par = []; foreach ($pc as $i => $k) $par[] = [$i, $k];
mt_srand(crc32($argv[3])); $st = null; $out = []; $dir = SleepNights::dir();
for ($n = 20; $n < count($c); $n += 7) {
    $t0 = $ws + 60 * $n + mt_rand(0, 40);
    $m = ['rx' => $t0, 'ts' => $t0, 'idle' => false, 'as' => '18:30', 'ae' => '08:00', 'frameAge' => 5, 'tg' => false, 'night' => $argv[3], 'ws' => $ws, 'we' => $d['window']['end_ts'],
          'c' => array_slice($c, 0, $n), 'lv' => array_slice($lv, 0, $n), 'cls' => substr($cls, 0, $n), 'pos' => substr($p, 0, $n), 'par' => array_values(array_filter($par, fn($v) => $v[0] < $n)), 'cry' => []];
    $st = Live::compute($m, $e, $t0, $st); file_put_contents($dir . '/live_state.json', json_encode($st));
    $now = $t0 + mt_rand(0, 300);                                                  // urzadzenie liczy do 5 min po odczycie ze strony
    $cam = SleepStats::cameraSleep($e, 16);
    file_put_contents($argv[4] . '.' . $now, json_encode(['camSleep' => implode(';', array_map(static fn($n) => intdiv($n['placed'], 60) . ',' . intdiv($n['end'], 60) . ',' . ($n['known'] ? 1 : 0) . ','
        . implode('|', array_map(static fn($x) => intdiv($x[0], 60) . '-' . intdiv($x[1], 60), $n['segs'])), $cam))] + Live::device($t0)));
    $ln = Live::night($now); if ($ln !== null) $cam[] = $ln;
    $N = (new DateTimeImmutable())->setTimestamp($now); $l = Domain::loadLatestEntries($e, $N, $cam); $s = Domain::buildDayStats($e, $N, $cam)['stats'];
    $r = sprintf('%d %d %d %d %d |', $now, $l['sleepInProgress'], $l['sleepInProgress'] ? $l['sleepStartedTime']->getTimestamp() : 0, $l['lastWakeTime'] ? $l['lastWakeTime']->getTimestamp() : 0, $l['sleepSrc'] === 'szacunek' ? 1 : 0);
    for ($i = 4; $i >= 0; $i--) $r .= sprintf(' %d/%d', $s[$i]['sleepDayMin'], $s[$i]['sleepNightMin']);
    $out[] = $r . sprintf(' est %d', $s[0]['sleepEstMin']);
}
@unlink($dir . '/live_state.json'); echo implode("\n", $out), "\n";
