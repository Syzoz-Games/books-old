<?php
declare(strict_types=1);
// Destructive fixture setup is confined to a separate, schema-only test database.
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/checkpoint-queue-integration.php';
$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
function process_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$mode=$argv[1]??'';$count=(int)($argv[2]??60);$now=time();$cycle=9000001;
if($mode==='seed'){
 process_check($count>=1&&$count<=100,'Invalid test size');
 process_check((int)$d->query('SELECT COUNT(*) FROM pipeline_cycles')->fetchColumn()===0,'Fixtures already exist');
 $requests=v2_atomic($d,function()use($d,$cycle,$now,$count){
  $d->exec("INSERT INTO pipeline_control(id,active_cycle,paused) VALUES(1,$cycle,0)");
  $d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES($cycle,'play',$now)");
  $d->prepare("INSERT INTO pipeline_runs(cycle_id,provider,ticket_hash,expected_sha,run_id,run_attempt,dispatched_at) VALUES(?,'google_play',?,?,'12345',1,?)")->execute([$cycle,hash('sha256',str_repeat('c',64)),str_repeat('a',40),$now]);
  $requests=[];$max=0;
  for($batch=1;$batch<=$count;$batch++){
   $records=[];$ids=[];
   for($i=0;$i<50;$i++){
    $p='com.queue.process.b'.$batch.'.g'.$i;
    $d->prepare("INSERT INTO games(package,platform,title) VALUES(?,'mobile','Before queued save')")->execute([$p]);$ids[]=$max=(int)$d->lastInsertId();
    $records[$p]=['metadata'=>['package_name'=>$p,'title'=>'Saved via durable queue','version_name'=>'2.0'],'categories'=>['GAME_PUZZLE'],'commerce'=>[],'play'=>['package'=>$p,'checked_at'=>$now,'install_count'=>123,'rating'=>4.5,'rating_count'=>47]];
   }
   $token=hash('sha256','process-lease-'.$batch);
   $d->prepare("INSERT INTO pipeline_batches(id,cycle_id,provider,game_ids,lease_token,lease_until) VALUES(?,?,'google_play',?,?,?)")->execute([$batch,$cycle,json_encode($ids),$token,$now+600]);
   $requests[]=['schema'=>2,'action'=>'submit','async_accept'=>true,'cycle'=>$cycle,'provider'=>'google_play','batch'=>$batch,'lease_token'=>$token,'records'=>$records,'deferred'=>[],'dispatch_token'=>str_repeat('c',64),'github'=>['run_id'=>'12345','sha'=>str_repeat('a',40),'attempt'=>1]];
  }
  $d->prepare("INSERT INTO pipeline_stages(cycle_id,provider,max_game_id,cursor_id,scan_done,discovery_done) VALUES(?,'google_play',?,?,1,1)")->execute([$cycle,$max,$max]);return $requests;
 });
 echo json_encode($requests,JSON_THROW_ON_ERROR),PHP_EOL;
}elseif($mode==='accept'){
 $r=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
 echo json_encode(pipeline_accept_queued_play($r),JSON_THROW_ON_ERROR),PHP_EOL;
}elseif($mode==='crash'){
 // Commit the claim, perform real catalog writes, then wait for SIGKILL BEFORE commit.
 $claim=v2_atomic($d,fn()=>checkpoint_queue_claim($d,$cycle,'google_play',time(),5));
 process_check($claim!==null,'Nothing to crash');$d->beginTransaction();
 $receipt=pipeline_request($claim['request']);
 checkpoint_queue_finish($d,$claim['id'],$claim['lease_token'],$receipt,time());
 echo json_encode(['kill_ready'=>true,'queue_id'=>$claim['id']]),PHP_EOL;flush();
 sleep(120);throw new LogicException('Parent failed to kill writer');
}elseif($mode==='after-crash'){
 process_check((int)$d->query("SELECT COUNT(*) FROM games WHERE title='Saved via durable queue'")->fetchColumn()===0,'Uncommitted catalog writes survived kill');
 process_check((int)$d->query("SELECT COUNT(*) FROM pipeline_checkpoint_queue WHERE state='done'")->fetchColumn()===0,'Receipt survived without commit');
 process_check((int)$d->query("SELECT COUNT(*) FROM pipeline_checkpoint_queue WHERE state='processing'")->fetchColumn()===1,'Durable claim disappeared');
 echo json_encode(['rollback_verified'=>true]),PHP_EOL;
}elseif($mode==='drain'){
 $start=microtime(true);$saved=0;while(pipeline_drain_queued_play()['state']==='committed')$saved++;
 echo json_encode(['committed_batches'=>$saved,'seconds'=>microtime(true)-$start]),PHP_EOL;
}elseif($mode==='verify'){
 $total=(int)$d->query('SELECT COUNT(*) FROM games')->fetchColumn();
 $saved=(int)$d->query("SELECT COUNT(*) FROM games g JOIN game_metrics m ON m.game_id=g.id JOIN game_details x ON x.game_id=g.id JOIN install_history_state h ON h.game_id=g.id WHERE g.title='Saved via durable queue' AND m.installs=123 AND m.rating_count=47 AND x.version='2.0' AND h.first_observed_at=g.release_ts AND g.release_basis='recorded'")->fetchColumn();
 process_check($total===$saved&&$saved===$count*50,'Canonical saved data mismatch');
 process_check((int)$d->query('SELECT COUNT(*) FROM install_samples')->fetchColumn()===$total,'History duplicated or lost');
 process_check((int)$d->query("SELECT COUNT(*) FROM pipeline_checkpoint_queue WHERE state='done' AND payload=''")->fetchColumn()===$count,'Missing receipts or retained payload');
 process_check(pipeline_stage_status($cycle,'google_play')['ready'],'Completion before/after drain incorrect');
 echo json_encode(['saved_games_verified'=>$saved,'receipts_verified'=>$count,'history_no_duplicates'=>true,'ready'=>true]),PHP_EOL;
}else throw new InvalidArgumentException('Unknown test action');
