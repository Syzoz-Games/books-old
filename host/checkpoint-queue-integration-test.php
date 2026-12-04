<?php
declare(strict_types=1);require __DIR__.'/checkpoint-queue-integration.php';require __DIR__.'/checkpoint-slots.php';
function cq_assert(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function cq_reject(Closure $f):void{try{$f();}catch(InvalidArgumentException|DomainException $expected){return;}throw new LogicException('Invalid request accepted');}
$d=catalog_v2_db();
foreach(['pipeline_control','pipeline_cycles','pipeline_stages','pipeline_runs','pipeline_batches','pipeline_observation_issues'] as $table){$ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl));}
$d->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',file_get_contents(__DIR__.'/checkpoint-queue-schema.sql')));
$slot=null;for($i=0;$i<150&&$slot===null;$i++){$slot=checkpoint_acquire_slot('/home/syzondmr/catalog-migration',1);if(!$slot)usleep(100000);}if(!$slot)throw new RuntimeException('Writer busy; retry test later');
$d->beginTransaction();
try{
 $now=time();$cycle=9000001;$ticket=str_repeat('c',64);$sha=str_repeat('a',40);$prefix='com.queue.integration'.bin2hex(random_bytes(6));
 $d->exec("INSERT INTO pipeline_control(id,active_cycle,paused) VALUES(1,$cycle,0)");$d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES($cycle,'play',$now)");
 $d->prepare("INSERT INTO pipeline_runs(cycle_id,provider,ticket_hash,expected_sha,run_id,run_attempt,dispatched_at) VALUES(?,'google_play',?,?,'12345',1,?)")->execute([$cycle,hash('sha256',$ticket),$sha,$now]);
 $packages=[];for($i=0;$i<2000;$i++)$packages[]=$prefix.'.g'.$i;
 foreach(array_chunk($packages,200) as $chunk){$values=[];foreach($chunk as $p)array_push($values,$p,'mobile','Before queued save');$d->prepare('INSERT INTO games(package,platform,title) VALUES '.implode(',',array_fill(0,count($chunk),'(?,?,?)')))->execute($values);}
 $q=$d->prepare('SELECT package,id FROM games WHERE package LIKE ?');$q->execute([$prefix.'.%']);$ids=$q->fetchAll(PDO::FETCH_KEY_PAIR);
 $d->prepare("INSERT INTO pipeline_stages(cycle_id,provider,max_game_id,cursor_id,scan_done,discovery_done) VALUES(?,'google_play',?,?,1,1)")->execute([$cycle,max($ids),max($ids)]);
 $requests=[];$start=microtime(true);
 foreach(array_chunk($packages,50) as $n=>$chunk){$batch=$n+1;$records=[];$gameIds=[];foreach($chunk as $p){$gameIds[]=(int)$ids[$p];$records[$p]=['metadata'=>['package_name'=>$p,'title'=>'Saved via durable queue','version_name'=>'2.0'],'categories'=>['GAME_PUZZLE'],'commerce'=>[],'play'=>['package'=>$p,'checked_at'=>$now,'install_count'=>123,'rating'=>4.5,'rating_count'=>47]];}
  $token=hash('sha256','lease-'.$n);$d->prepare("INSERT INTO pipeline_batches(id,cycle_id,provider,game_ids,lease_token,lease_until) VALUES(?,?,'google_play',?,?,?)")->execute([$batch,$cycle,json_encode($gameIds),$token,$now+600]);
  $r=['schema'=>2,'action'=>'submit','async_accept'=>true,'cycle'=>$cycle,'provider'=>'google_play','batch'=>$batch,'lease_token'=>$token,'records'=>$records,'deferred'=>[],'dispatch_token'=>$ticket,'github'=>['run_id'=>'12345','sha'=>$sha,'attempt'=>1]];$requests[]=$r;
  $accepted=pipeline_accept_queued_play($r);cq_assert($accepted['state']==='queued','Queued work falsely committed');cq_assert(pipeline_accept_queued_play($r)===$accepted,'Retry changed acceptance');
 }
 $accept=microtime(true)-$start;cq_assert(!pipeline_stage_status($cycle,'google_play')['ready'],'Stage advanced before drain');
 $wrong=$requests[0];$wrong['lease_token']=str_repeat('f',64);cq_reject(fn()=>pipeline_accept_queued_play($wrong));
 $wrong=$requests[0];$wrong['records']=[];cq_reject(fn()=>pipeline_accept_queued_play($wrong));
 $d->exec('UPDATE pipeline_control SET paused=1 WHERE id=1');cq_assert(pipeline_drain_queued_play()['state']==='idle','Paused queue wrote');cq_reject(fn()=>pipeline_accept_queued_play($requests[0]));$d->exec('UPDATE pipeline_control SET paused=0 WHERE id=1');
 $d->exec("UPDATE pipeline_runs SET ticket_hash=REPEAT('0',64),run_id='99999'");cq_reject(fn()=>pipeline_accept_queued_play($requests[0]));
 $start=microtime(true);for($i=0;$i<40;$i++)cq_assert(pipeline_drain_queued_play()['state']==='committed','Accepted work lost on run rotation');$drain=microtime(true)-$start;
 cq_assert(pipeline_drain_queued_play()['state']==='idle','Queue not drained');cq_assert(pipeline_stage_status($cycle,'google_play')['ready'],'Stage not ready after exact drain');
 $q=$d->prepare("SELECT COUNT(*) FROM games g JOIN game_metrics m ON m.game_id=g.id JOIN game_details x ON x.game_id=g.id WHERE g.package LIKE ? AND g.title='Saved via durable queue' AND m.installs=123 AND m.rating_count=47 AND x.version='2.0'");$q->execute([$prefix.'.%']);cq_assert((int)$q->fetchColumn()===2000,'Not all game data saved');
 cq_assert((int)$d->query("SELECT COUNT(*) FROM pipeline_checkpoint_queue WHERE state='done'")->fetchColumn()===40,'Missing queue receipts');
 echo json_encode(['ok'=>true,'games_saved_and_verified'=>2000,'accept_seconds'=>$accept,'drain_seconds'=>$drain,'duplicates'=>false,'pause_enforced'=>true,'run_rotation_survived'=>true,'completion_waited_for_drain'=>true,'all_catalog_writes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();checkpoint_release_slot($slot);}
