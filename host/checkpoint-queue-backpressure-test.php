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
 $rejected=false;try{pipeline_accept_queued_play($request);}catch(CheckpointQueueFull $e){$rejected=$e->getMessage()==='Queue backlog at high water';}
 pressure_check($rejected,'High water did not reject new work for retry');
 pressure_check($d->query('SELECT state FROM pipeline_batches WHERE id=1')->fetchColumn()==='leased','Rejected intake changed batch');
 $d->exec('DELETE FROM pipeline_checkpoint_queue ORDER BY id LIMIT 1');$receipt=pipeline_accept_queued_play($request);
 pressure_check($receipt['state']==='queued','Capacity recovery failed');
 pressure_check(pipeline_accept_queued_play($request)===$receipt,'High water rejected already accepted retry');
 pressure_check((int)$d->query('SELECT COUNT(*) FROM pipeline_checkpoint_queue')->fetchColumn()===2000,'Retry duplicated backlog');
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
 echo json_encode(['high_water_retry'=>true,'no_false_acknowledgement'=>true,'capacity_recovery'=>true,'accepted_retry_allowed'=>true,'bounded_cleanup_preserves_pending_active_recent'=>true,'all_changes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
