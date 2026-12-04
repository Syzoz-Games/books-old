<?php
declare(strict_types=1);
require_once __DIR__.'/pipeline-claims.php';require_once __DIR__.'/maintenance-gate.php';
/** Controller-only API. No worker may invoke stage transitions. */
function pipeline_start_cycle():array {
 $lock=v2_maintenance_lock();if($lock===null)return ['state'=>'busy','reason'=>'maintenance'];
 try{
 $d=catalog_v2_db();return v2_atomic($d,function()use($d){
  $control=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();
  if(!$control||(int)$control['paused'])return ['state'=>'paused'];
  if($control['active_cycle']!==null){$q=$d->prepare('SELECT id,state FROM pipeline_cycles WHERE id=?');$q->execute([$control['active_cycle']]);return $q->fetch()?:throw new RuntimeException('Missing active cycle');}
  $d->prepare("INSERT INTO pipeline_cycles(state,created_at) VALUES('play',?)")->execute([time()]);$id=(int)$d->lastInsertId();
  foreach(['google_play'=>'mobile','steam'=>'windows'] as $provider=>$platform){$q=$d->prepare('SELECT COALESCE(MAX(id),0) FROM games WHERE platform=?');$q->execute([$platform]);$max=(int)$q->fetchColumn();$d->prepare('INSERT INTO pipeline_stages(cycle_id,provider,max_game_id) VALUES(?,?,?)')->execute([$id,$provider,$max]);}
  $d->prepare('UPDATE pipeline_control SET active_cycle=? WHERE id=1')->execute([$id]);return ['id'=>$id,'state'=>'play'];
 });
 }finally{v2_maintenance_unlock($lock);}
}
function pipeline_stage_status(int $cycle,string $provider):array {
 pipeline_provider($provider);$d=catalog_v2_db();$q=$d->prepare('SELECT scan_done,discovery_done,rankings_done,cursor_id,max_game_id FROM pipeline_stages WHERE cycle_id=? AND provider=?');$q->execute([$cycle,$provider]);$stage=$q->fetch();if(!$stage)throw new RuntimeException('Missing stage');
 $q=$d->prepare("SELECT state,COUNT(*) n FROM pipeline_batches WHERE cycle_id=? AND provider=? GROUP BY state");$q->execute([$cycle,$provider]);$counts=['done'=>0,'leased'=>0];foreach($q as $r)$counts[$r['state']]=(int)$r['n'];
 $ownersDone=true;if($provider==='steam'){$q=$d->prepare('SELECT state FROM pipeline_owner_runs WHERE cycle_id=?');$q->execute([$cycle]);$ownersDone=$q->fetchColumn()==='done';}
 $q=$d->prepare('SELECT COUNT(*) FROM pipeline_observation_issues WHERE cycle_id=? AND provider=?');$q->execute([$cycle,$provider]);$deferred=(int)$q->fetchColumn();
 $discoveryDeferred=0;$discoveryDue=0;
 $q=$d->prepare("SELECT COUNT(*) total,COALESCE(SUM(last_cycle<?),0) due FROM pipeline_discovery_issues WHERE provider=?");$q->execute([$cycle,$provider]);$r=$q->fetch();$discoveryDeferred=(int)$r['total'];$discoveryDue=(int)$r['due'];
 $release=['pending'=>0,'due'=>0];if($provider==='google_play'){require_once __DIR__.'/play-release-search.php';$release=pipeline_release_status($cycle);}
 $pending=array_sum($counts)-$counts['done'];$ready=(bool)$stage['scan_done']&&(bool)$stage['discovery_done']&&($provider!=='steam'||(bool)$stage['rankings_done'])&&$pending===0&&$ownersDone&&$discoveryDue===0&&$release['due']===0;
 return ['ready'=>$ready,'owners_done'=>$ownersDone,'deferred_observations'=>$deferred,'deferred_discovery_observations'=>$discoveryDeferred,'discovery_retries_due'=>$discoveryDue,'release_search_pending'=>$release['pending'],'release_search_due'=>$release['due'],'batches'=>$counts,'pending'=>$pending,'scan_done'=>(bool)$stage['scan_done'],'discovery_done'=>(bool)$stage['discovery_done'],'rankings_done'=>(bool)$stage['rankings_done'],'cursor_id'=>(int)$stage['cursor_id'],'max_game_id'=>(int)$stage['max_game_id']];
}
/** Caller must have verified the exact current GitHub run completed successfully. */
function pipeline_advance_provider(int $cycle,string $provider):array {
 pipeline_provider($provider);$d=catalog_v2_db();return v2_atomic($d,function()use($d,$cycle,$provider){
  $control=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();
  if(!$control||(int)$control['paused'])return ['state'=>'paused'];
  if((int)$control['active_cycle']!==$cycle)throw new RuntimeException('Inactive cycle');
  $q=$d->prepare('SELECT state FROM pipeline_cycles WHERE id=? FOR UPDATE');$q->execute([$cycle]);$state=$q->fetchColumn();$expected=$provider==='google_play'?'play':'steam';
  if($state!==$expected)throw new RuntimeException('Unexpected stage transition');
  $status=pipeline_stage_status($cycle,$provider);if(!$status['ready'])return ['state'=>$state,'advanced'=>false,'status'=>$status];
  $next=$provider==='google_play'?'steam':'index';$d->prepare('UPDATE pipeline_cycles SET state=? WHERE id=?')->execute([$next,$cycle]);return ['state'=>$next,'advanced'=>true];
 });
}
/** Controller-only, invoked after the current cycle's finite indexing task is verified ready. */
function pipeline_finish_index(int $cycle):array {
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$cycle){
  $control=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();
  if(!$control||(int)$control['paused'])return ['state'=>'paused'];
  if((int)$control['active_cycle']!==$cycle)throw new RuntimeException('Inactive cycle');
  $q=$d->prepare('SELECT state FROM pipeline_cycles WHERE id=? FOR UPDATE');$q->execute([$cycle]);if($q->fetchColumn()!=='index')throw new RuntimeException('Indexing is not active');
  $q=$d->prepare('SELECT state FROM pipeline_index_runs WHERE cycle_id=?');$q->execute([$cycle]);if($q->fetchColumn()!=='ready')throw new RuntimeException('Index completion has not been recorded');
  $d->prepare("UPDATE pipeline_cycles SET state='done',completed_at=? WHERE id=?")->execute([time(),$cycle]);$d->exec('UPDATE pipeline_control SET active_cycle=NULL WHERE id=1');return ['state'=>'done','cycle'=>$cycle];
 });
}
