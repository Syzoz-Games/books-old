<?php
declare(strict_types=1);require_once __DIR__.'/pipeline-cycle.php';require_once __DIR__.'/search-sync.php';require_once __DIR__.'/growth-maintenance.php';require_once __DIR__.'/maintenance-gate.php';
/** Snapshot only the pending revisions; page loads never call this controller API. */
function pipeline_capture_index(int $cycle):array {
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$cycle){
  $q=$d->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1 FOR UPDATE');$control=$q->fetch();if(!$control||(int)$control['paused']||(int)$control['active_cycle']!==$cycle)throw new RuntimeException('Index cycle is not active');
  $q=$d->prepare('SELECT state FROM pipeline_cycles WHERE id=?');$q->execute([$cycle]);if($q->fetchColumn()!=='index')throw new RuntimeException('Provider stages must finish before indexing');
  $q=$d->prepare('SELECT * FROM pipeline_index_runs WHERE cycle_id=?');$q->execute([$cycle]);$existing=$q->fetch();if($existing)return $existing;
  $at=time();$d->prepare('INSERT INTO pipeline_index_runs(cycle_id,captured_at) VALUES(?,?)')->execute([$cycle,$at]);$d->prepare('INSERT INTO pipeline_index_items(cycle_id,game_id,revision) SELECT ?,game_id,revision FROM search_index_queue')->execute([$cycle]);return ['cycle_id'=>$cycle,'captured_at'=>$at,'state'=>'pending'];
 });
}
function pipeline_index_step(int $cycle):array {
 $lock=v2_maintenance_lock();if($lock===null)return ['state'=>'busy'];
 try{
  $run=pipeline_capture_index($cycle);if($run['state']==='ready')return ['state'=>'ready','cycle'=>$cycle];
  // Keep the combined search/growth pass below the controller's 50-second
  // request limit, while giving the captured growth backlog useful CPU time.
  $search=v2_search_sync(10,$cycle);$deadline=microtime(true)+20;$growth=0;do{$n=v2_growth_maintain(200,(int)$run['captured_at']);$growth+=$n;}while($n>0&&microtime(true)<$deadline);
  $d=catalog_v2_db();$q=$d->prepare('SELECT COUNT(*) FROM install_history_state WHERE growth_refresh_at<=?');$q->execute([$run['captured_at']]);$pendingGrowth=(int)$q->fetchColumn();
  $ready=$search['state']==='ready'&&$pendingGrowth===0;
  if($ready)$d->prepare("UPDATE pipeline_index_runs SET state='ready',completed_at=? WHERE cycle_id=?")->execute([time(),$cycle]);
  return ['state'=>$ready?'ready':'pending','cycle'=>$cycle,'search'=>$search,'growth'=>['processed'=>$growth,'pending'=>$pendingGrowth]];
 }finally{v2_maintenance_unlock($lock);}
}
