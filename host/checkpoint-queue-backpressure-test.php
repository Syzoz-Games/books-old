<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/checkpoint-queue-integration.php';$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
function pressure_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$requests=json_decode(file_get_contents(__DIR__.'/test-requests.json'),true,512,JSON_THROW_ON_ERROR);$request=$requests[0];
$d->beginTransaction();
try{
 $d->exec('DELETE FROM pipeline_checkpoint_queue');$d->exec("UPDATE pipeline_batches SET state='leased',payload_hash=NULL,receipt=NULL,completed_at=NULL WHERE id=1");
 $put=$d->prepare("INSERT INTO pipeline_checkpoint_queue(request_key,payload_hash,cycle_id,provider,payload,accepted_at) VALUES(UNHEX(?),UNHEX(?),9000001,'google_play','{}',?)");
 for($i=0;$i<2000;$i++)$put->execute([hash('sha256','backpressure-'.$i),str_repeat('a',64),time()]);
 $d->exec('UPDATE pipeline_batches SET lease_until=UNIX_TIMESTAMP()-1 WHERE id=1');
 $beforeRenew=time();
 $rejected=false;try{pipeline_accept_queued_play($request);}catch(CheckpointQueueFull $e){$rejected=$e->getMessage()==='Queue backlog at high water';}
 pressure_check($rejected,'High water did not reject new work for retry');
 pressure_check($d->query('SELECT state FROM pipeline_batches WHERE id=1')->fetchColumn()==='leased','Rejected intake changed batch');
 pressure_check((int)$d->query('SELECT lease_until FROM pipeline_batches WHERE id=1')->fetchColumn()>=$beforeRenew+600,'Capacity wait did not retain the live owner');
 $wrong=$request;$wrong['lease_token']=str_repeat('f',64);
 $d->exec('UPDATE pipeline_batches SET lease_until=123 WHERE id=1');
 $lost=false;try{pipeline_accept_queued_play($wrong);}catch(CheckpointLeaseSuperseded $e){$lost=true;}
 pressure_check($lost,'Reassigned lease did not produce an explicit conflict');
 pressure_check((int)$d->query('SELECT lease_until FROM pipeline_batches WHERE id=1')->fetchColumn()===123,'Stale owner extended another lease');
 $d->exec('DELETE FROM pipeline_checkpoint_queue ORDER BY id LIMIT 1');$receipt=pipeline_accept_queued_play($request);
 pressure_check($receipt['state']==='queued','Capacity recovery failed');
 pressure_check(pipeline_accept_queued_play($request)===$receipt,'High water rejected already accepted retry');
 pressure_check((int)$d->query('SELECT COUNT(*) FROM pipeline_checkpoint_queue')->fetchColumn()===2000,'Retry duplicated backlog');
 // Reproduce a fresh-cycle restart with 2,001 preserved old uploads. The old
 // global count rejected every active-cycle upload even though its queue was empty.
 $d->exec("UPDATE pipeline_checkpoint_queue SET cycle_id=8999999,state='queued'");
 $d->exec("UPDATE pipeline_batches SET state='leased' WHERE id=1");
 $d->prepare("INSERT INTO pipeline_cycles(id,state,created_at,completed_at) VALUES(8999999,'superseded',?,?)")->execute([time()-60,time()]);
 $d->exec("UPDATE pipeline_checkpoint_queue SET request_key=UNHEX(SHA2(CONCAT('old-',id),256))");
 $d->exec("INSERT INTO pipeline_checkpoint_queue(request_key,payload_hash,cycle_id,provider,payload,accepted_at) VALUES(UNHEX(SHA2('old-extra',256)),UNHEX(REPEAT('a',64)),8999999,'google_play','{}',UNIX_TIMESTAMP())");
 $beforeOld=$d->query("SELECT id,payload,payload_hash,state FROM pipeline_checkpoint_queue WHERE cycle_id=8999999 ORDER BY id")->fetchAll();
 $fresh=pipeline_accept_queued_play($request);
 pressure_check($fresh['state']==='queued','Superseded backlog blocked active cycle');
 pressure_check(pipeline_accept_queued_play($request)===$fresh,'Fresh-cycle acceptance replay duplicated');
 pressure_check((int)$d->query('SELECT COUNT(*) FROM pipeline_checkpoint_queue WHERE cycle_id=9000001')->fetchColumn()===1,'Fresh-cycle queue was not isolated');
 pressure_check($d->query("SELECT id,payload,payload_hash,state FROM pipeline_checkpoint_queue WHERE cycle_id=8999999 ORDER BY id")->fetchAll()===$beforeOld,'Old payloads were changed or lost');
 $d->exec('DELETE FROM pipeline_checkpoint_queue');$old=time()-8*86400;
 $d->prepare("INSERT INTO pipeline_cycles(id,state,created_at,completed_at) VALUES(9000002,'done',?,?)")->execute([$old,$old]);
 $put=$d->prepare("INSERT INTO pipeline_checkpoint_queue(request_key,payload_hash,cycle_id,provider,payload,state,accepted_at,completed_at) VALUES(UNHEX(?),UNHEX(?),?,'google_play','',?,?,?)");
 for($i=0;$i<1005;$i++)$put->execute([hash('sha256','cleanup-'.$i),str_repeat('a',64),9000002,'done',$old,$old]);
 foreach([[9000001,'done',$old],[9000002,'queued',null],[9000002,'done',time()]] as $n=>[$cycle,$state,$at])$put->execute([hash('sha256','keep-'.$n),str_repeat('b',64),$cycle,$state,$old,$at]);
 pressure_check(checkpoint_queue_cleanup($d,time())===1000,'Cleanup was not bounded');
 pressure_check(checkpoint_queue_cleanup($d,time())===5,'Old completed receipts were retained');
 pressure_check((int)$d->query('SELECT COUNT(*) FROM pipeline_checkpoint_queue')->fetchColumn()===3,'Cleanup removed pending, active-cycle or recent receipts');
 $put->execute([hash('sha256','orphan-receipt'),str_repeat('b',64),9000003,'done',$old,$old]);
 pressure_check(checkpoint_queue_cleanup($d,time())===1,'Cycle cleanup orphaned a retained receipt permanently');
 echo json_encode(['high_water_retry'=>true,'capacity_wait_renews_owner'=>true,'stale_owner_cannot_renew'=>true,'superseded_backlog_does_not_block'=>true,'old_payloads_preserved'=>true,'no_false_acknowledgement'=>true,'capacity_recovery'=>true,'accepted_retry_allowed'=>true,'bounded_cleanup_preserves_pending_active_recent'=>true,'all_changes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
