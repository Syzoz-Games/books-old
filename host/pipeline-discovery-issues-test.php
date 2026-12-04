<?php
declare(strict_types=1);
require __DIR__.'/pipeline-protocol.php';
$d=catalog_v2_db();if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated test database required');
function di_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function di_reject(Closure $f):void{try{$f();}catch(InvalidArgumentException $e){return;}throw new LogicException('Expected rejection');}
foreach(['pipeline_control','pipeline_cycles','pipeline_stages','pipeline_discovery_plans','pipeline_discovery_pages','pipeline_discovery_issues','pipeline_discovery_retry_receipts'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
$d->beginTransaction();
try{
 $p='com.discovery.retry'.bin2hex(random_bytes(6));$slot=crc32($p)%60;$now=time();
 $d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(1,'play',1),(2,'play',1),(3,'play',1),(4,'play',1)");$d->exec('INSERT INTO pipeline_control VALUES(1,1,0)');
 $d->exec("INSERT INTO pipeline_stages(cycle_id,provider,max_game_id,scan_done,discovery_done) VALUES(1,'google_play',0,1,0),(2,'google_play',0,1,1),(3,'google_play',0,1,1),(4,'google_play',0,1,1)");
 pipeline_discovery_plan(1,'google_play',['snapshot'=>'2026-12-04_123456789','pages'=>1]);
 pipeline_discovery_page(1,'google_play',0,hash('sha256',$p),1,[$p]);
 $deferred=[$p=>['code'=>'play_category_unavailable','checked_at'=>$now]];
 $reply=pipeline_discovery_submit(1,0,0,[$p],[],[],$deferred);
 di_check($reply['processed']===1&&$reply['result']['deferred_discovery_observations']===1,'Missing category blocked sitemap or lost issue');
 di_check(pipeline_discovery_submit(1,0,0,[$p],[],[],$deferred)===$reply,'Lost acknowledgement replay changed');
 di_check((int)$d->query('SELECT attempts FROM pipeline_discovery_issues')->fetchColumn()===1,'Replay double counted');
 $q=$d->prepare('SELECT COUNT(*) FROM games WHERE package=?');$q->execute([$p]);di_check((int)$q->fetchColumn()===0,'Unknown category created a game');
 di_check(pipeline_discovery_retry_current(1,$slot)['packages']===[],'Repeated unresolved identity in same cycle');
 di_reject(fn()=>pipeline_validate_discovery_deferred([$p=>['code'=>'provider_read_failed','checked_at'=>$now]]));
 di_reject(fn()=>pipeline_discovery_submit(1,0,0,[$p],[],[$p=>['evidence'=>'play_rpc_not_found']],$deferred));
 $d->exec('UPDATE pipeline_control SET active_cycle=2');
 di_check(!pipeline_stage_status(2,'google_play')['ready'],'Stage ignored due retries');
 di_check(pipeline_discovery_retry_current(2,$slot)['packages']===[$p],'Later cycle lost durable retry');
 di_reject(fn()=>pipeline_discovery_retry_submit(2,($slot+1)%60,[$p],[],[],$deferred));
 $again=pipeline_discovery_retry_submit(2,$slot,[$p],[],[],$deferred);
 di_check(pipeline_discovery_retry_submit(2,$slot,[$p],[],[],$deferred)===$again,'Retry acknowledgement changed');
 di_check((int)$d->query('SELECT attempts FROM pipeline_discovery_issues')->fetchColumn()===2,'Retry attempts incorrect');
 di_check(pipeline_stage_status(2,'google_play')['ready'],'Recorded later observation did not finish retry');
 $d->exec('UPDATE pipeline_control SET active_cycle=3');
 $record=['metadata'=>['package_name'=>$p,'title'=>'Recovered category test','version_name'=>'1.0'],'categories'=>['GAME_PUZZLE'],'commerce'=>[],'play'=>['package'=>$p,'checked_at'=>$now,'install_count'=>123,'rating'=>4.5,'rating_count'=>47]];
 $recovered=pipeline_discovery_retry_submit(3,$slot,[$p],[$p=>$record],[],[]);
 di_check(pipeline_discovery_retry_submit(3,$slot,[$p],[$p=>$record],[],[])===$recovered,'Resolved receipt lost after issue removal');
 $q->execute([$p]);di_check((int)$q->fetchColumn()===1,'Recovered listing not imported');
 di_check((int)$d->query('SELECT COUNT(*) FROM pipeline_discovery_issues')->fetchColumn()===0,'Recovered issue not cleared');
 $game=$d->prepare('SELECT * FROM games WHERE package=?');$game->execute([$p]);$before=$game->fetch();
 pipeline_save_discovery_outcomes($d,3,[],$deferred);$d->exec('UPDATE pipeline_control SET active_cycle=4');
 $excluded=[$p=>['availability'=>'excluded','evidence'=>'play_rpc_not_found']];
 pipeline_discovery_retry_submit(4,$slot,[$p],[],$excluded,[]);
 $game->execute([$p]);di_check($game->fetch()===$before,'Discovery retry changed saved game availability');
 $d->exec('UPDATE pipeline_control SET paused=1');
 $rejected=false;try{pipeline_discovery_retry_current(4,$slot);}catch(RuntimeException $e){$rejected=true;}di_check($rejected,'Pause ignored');
 echo json_encode(['ok'=>true,'unknown_not_imported'=>true,'issue_saved_atomically'=>true,'replay_idempotent'=>true,'later_cycle_retries_without_sitemap'=>true,'resolved_game_imported'=>true,'saved_availability_preserved'=>true,'outages_still_rejected'=>true,'all_writes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
