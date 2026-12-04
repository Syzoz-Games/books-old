<?php
declare(strict_types=1);
require __DIR__.'/pipeline-protocol.php';require_once __DIR__.'/play-release-search.php';
$d=catalog_v2_db();if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated test database required');
function rs_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function rs_reject(Closure $f):void{try{$f();}catch(InvalidArgumentException $e){return;}throw new LogicException('Expected rejection');}
foreach(['pipeline_control','pipeline_cycles','pipeline_stages','pipeline_batches','pipeline_observation_issues','pipeline_discovery_issues','play_release_search','play_release_search_receipts'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
$d->beginTransaction();
try{
 $now=time();$version=play_release_regions()['source_version'];$regions=count(play_release_regions()['regions']);
 $d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(1,'play',1),(2,'play',1)");$d->exec('INSERT INTO pipeline_control VALUES(1,1,0)');
 $d->exec("INSERT INTO pipeline_stages(cycle_id,provider,max_game_id,scan_done,discovery_done) VALUES(1,'google_play',0,1,1),(2,'google_play',0,1,1)");
 $revision='2026-11-18T17:06:10Z';
 $make=function(bool $history=true)use($d,$now,$revision){
  $p='com.release.test'.bin2hex(random_bytes(6));
  $record=['metadata'=>['package_name'=>$p,'title'=>'Release region test','version_name'=>'1.0','update_date'=>$revision],'categories'=>['GAME_PUZZLE'],'commerce'=>[],
    'play'=>['package'=>$p,'checked_at'=>$now,'release_fallback_ts'=>strtotime($revision)]];
  if($history)$record['play']['install_count']=123;
  v2_apply_update_envelope(['schema'=>1,'kind'=>'google_play','details_mode'=>'worker_patch','records'=>[$p=>$record]]);
  $q=$d->prepare('SELECT id FROM games WHERE package=?');$q->execute([$p]);return [$p,(int)$q->fetchColumn(),crc32($p)%60];
 };
 $game=function(int $id)use($d){$q=$d->prepare('SELECT release_ts,release_basis,store_release_ts FROM games WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);};
 [$p,$id,$slot]=$make();
 rs_check($game($id)['release_basis']==='unknown','Fallback applied before region search');
 rs_check(!pipeline_stage_status(1,'google_play')['ready'],'Stage ignored due release search');
 $base=['listing_revision'=>$revision];
 rs_reject(fn()=>pipeline_release_submit(1,($slot+1)%60,$version,0,$now,[$p=>$base+['next_region'=>3,'release_ts'=>1541107768]]));
 $found=pipeline_release_submit(1,$slot,$version,0,$now,[$p=>$base+['next_region'=>3,'release_ts'=>1541107768]]);
 rs_check(pipeline_release_submit(1,$slot,$version,0,$now,[$p=>$base+['next_region'=>3,'release_ts'=>1541107768]])===$found,'Lost acknowledgement changed receipt');
 rs_check((int)$game($id)['release_ts']===1541107768&&$game($id)['release_basis']==='store','Confirmed region date not saved');
 $q=$d->prepare('SELECT first_observed_at FROM install_history_state WHERE game_id=?');$q->execute([$id]);rs_check((int)$q->fetchColumn()===$now,'Chart history changed');
 [$p2,$id2,$slot2]=$make();
 pipeline_release_submit(1,$slot2,$version,0,$now,[$p2=>$base+['next_region'=>8]]);
 rs_check(pipeline_release_current(1,$slot2,$version)['next_region']===8,'Saved regional progress lost');
 pipeline_release_submit(1,$slot2,$version,8,$now,[$p2=>$base+['next_region'=>8,'unavailable'=>true]]);
 rs_check(pipeline_release_current(1,$slot2,$version)['games']===[],'Unavailable region retried without bound');
 rs_check($game($id2)['release_basis']==='unknown','Timeout became fallback');
 rs_check(pipeline_stage_status(1,'google_play')['ready'],'Durable deferred search blocked cycle');
 $d->exec('UPDATE pipeline_control SET active_cycle=2');
 rs_check(pipeline_release_current(2,$slot2,$version)['next_region']===8,'Next cycle restarted instead of resuming');
 $d->prepare('UPDATE play_release_search SET next_region=? WHERE game_id=?')->execute([$regions-1,$id2]);
 pipeline_release_submit(2,$slot2,$version,$regions-1,$now,[$p2=>$base+['next_region'=>$regions]]);
 rs_check($game($id2)['release_basis']==='recorded'&&(int)$game($id2)['release_ts']===$now,'Exhausted search did not use earliest chart date');
 [$p3,$id3,$slot3]=$make(false);
 $d->prepare('UPDATE play_release_search SET next_region=? WHERE game_id=?')->execute([$regions-1,$id3]);
 pipeline_release_submit(2,$slot3,$version,$regions-1,$now,[$p3=>$base+['next_region'=>$regions]]);
 rs_check($game($id3)['release_basis']==='update'&&(int)$game($id3)['release_ts']===strtotime($revision),'Missing chart did not fall back to update date');
 [$p4,$id4,$slot4]=$make();
 rs_reject(fn()=>pipeline_release_submit(2,$slot4,$version,0,$now,[$p4=>$base+['next_region'=>$regions]]));
 rs_reject(fn()=>pipeline_release_submit(2,$slot4,$version,0,$now,[$p4=>$base+['next_region'=>0]]));
 rs_reject(fn()=>pipeline_release_submit(2,$slot4,$version,0,$now,[$p4=>$base+['next_region'=>1,'unavailable'=>true,'release_ts'=>1]]));
 play_release_enqueue($d,$id4,$p4,'changed');
 rs_reject(fn()=>pipeline_release_submit(2,$slot4,$version,0,$now,[$p4=>$base+['next_region'=>8]]));
 rs_check(pipeline_release_current(2,$slot4,$version)['games'][0]['listing_revision']==='changed','Changed listing retained stale revision');
 echo json_encode(['ok'=>true,'regions'=>$regions,'resume_after_timeout'=>true,'timeout_never_uses_fallback'=>true,'first_region_release_saved'=>true,'history_preserved'=>true,'chart_then_update_after_exhaustion'=>true,'replay_idempotent'=>true,'revision_fenced'=>true,'all_writes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
