<?php
declare(strict_types=1);require __DIR__.'/pipeline-protocol.php';
function discovery_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function must_reject(Closure $f):void{try{$f();throw new LogicException('Invalid discovery operation accepted');}catch(InvalidArgumentException $expected){}}
$d=catalog_v2_db();$d->beginTransaction();
try{
 $control=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();discovery_check($control['active_cycle']===null,'Production cycle active');$d->exec('UPDATE pipeline_control SET paused=0 WHERE id=1');$cycle=(int)pipeline_start_cycle()['id'];
 $plan=['snapshot'=>'2026-12-03_12345678','pages'=>2];pipeline_discovery_plan($cycle,'google_play',$plan);
 must_reject(fn()=>pipeline_discovery_plan($cycle,'google_play',['snapshot'=>'2026-12-03_87654321','pages'=>2]));
 $package='com.discovery.fixture'.bin2hex(random_bytes(8));$hash=hash('sha256',$package);pipeline_discovery_page($cycle,'google_play',0,$hash,1);
 discovery_check(pipeline_finish_discovery($cycle,'google_play')['state']==='pending','Incomplete pages marked done');
 must_reject(fn()=>pipeline_discovery_submit($cycle,0,0,[$package],[],[]));
 $excluded=[$package=>['evidence'=>'play_non_game_category','category'=>'TOOLS']];$receipt=pipeline_discovery_submit($cycle,0,0,[$package],[],$excluded);
 discovery_check($receipt['processed']===1&&pipeline_discovery_submit($cycle,0,0,[$package],[],$excluded)===$receipt,'Resume receipt failed');
 must_reject(fn()=>pipeline_discovery_submit($cycle,0,0,[$package],[],[$package=>['evidence'=>'play_rpc_not_found']]));
 must_reject(fn()=>pipeline_discovery_page($cycle,'google_play',0,hash('sha256','changed'),1));
 pipeline_discovery_page($cycle,'google_play',1,hash('sha256',''),0);discovery_check(pipeline_finish_discovery($cycle,'google_play')['state']==='done','Complete discovery not recognized');
 $d->prepare("UPDATE pipeline_cycles SET state='steam' WHERE id=?")->execute([$cycle]);pipeline_discovery_plan($cycle,'steam',['total'=>100,'page_size'=>100]);
 $appid=random_int(4200000000,4290000000);$steamPackage='steam:'.$appid;$q=$d->prepare('SELECT id FROM games WHERE package=?');$q->execute([$steamPackage]);discovery_check($q->fetchColumn()===false,'Fixture collision');
 pipeline_discovery_page($cycle,'steam',0,hash('sha256',$steamPackage),1,[$steamPackage]);$at=time();$frozen=pipeline_discovery_page($cycle,'steam',0,hash('sha256','steam:10'),1,['steam:10']);discovery_check($frozen['packages']===[$steamPackage],'Steam retry did not preserve saved page');
 $rows=[['appid'=>$appid,'name'=>'Discovered fixture','type'=>'game','windows'=>true]];$details=[['schema'=>1,'appid'=>$appid,'checked_at'=>$at]];
 $receipt=pipeline_steam_discovery_submit($cycle,0,0,[$steamPackage],$rows,$details,[],$at);discovery_check($receipt['processed']===1,'Steam insert not committed');
 discovery_check(pipeline_steam_discovery_submit($cycle,0,0,[$steamPackage],$rows,$details,[],$at)===$receipt,'Steam replay differs');
 discovery_check(pipeline_discovery_known([$steamPackage],'steam')===[$steamPackage],'Steam discovery missing canonical row');
 discovery_check(pipeline_finish_discovery($cycle,'steam')['state']==='done','Steam completion gate failed');
 echo json_encode(['ok'=>true,'fixed_snapshot'=>true,'page_resume'=>true,'incomplete_rejected'=>true,'conflicting_replay_rejected'=>true,'all_pages_gate'=>true,'steam_discovery_insert'=>true]),PHP_EOL;
}finally{$d->rollBack();}
