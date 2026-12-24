<?php // ten sam wydruk co sen_porownanie.cpp, liczony silnikiem strony
define('PANEL_DATA_DIR',$argv[4]??sys_get_temp_dir().'/brak'); require __DIR__.'/../../web-php/engine/bootstrap.php';
$r=new CsvRepository($argv[1]); $e=$r->allEntries(); $cam=isset($argv[4])?SleepStats::cameraSleep($e,16):[];
if(isset($argv[3])&&$argv[3]!=='') file_put_contents($argv[3],'{"camSleep":"'.implode(';',array_map(static fn($n)=>intdiv($n['placed'],60).','.intdiv($n['end'],60).','.($n['known']?1:0).','.implode('|',array_map(static fn($x)=>intdiv($x[0],60).'-'.intdiv($x[1],60),$n['segs'])),$cam)).'"}');
foreach(explode(',',$argv[2]) as $t){ $now=(new DateTimeImmutable())->setTimestamp((int)$t); $l=Domain::loadLatestEntries($e,$now,$cam); $d=Domain::buildDayStats($e,$now,$cam)['stats'];
 $est=$l['sleepSrc']==='szacunek'?1:0; printf("%d %d %d %d %d |",$t,$l['sleepInProgress'],$l['sleepInProgress']?$l['sleepStartedTime']->getTimestamp():0,$l['lastWakeTime']?$l['lastWakeTime']->getTimestamp():0,$est);
 for($i=4;$i>=0;$i--) printf(" %d/%d",$d[$i]['sleepDayMin'],$d[$i]['sleepNightMin']); printf(" est %d\n",$d[0]['sleepEstMin']); }
