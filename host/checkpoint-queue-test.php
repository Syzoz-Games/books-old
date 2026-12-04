<?php
declare(strict_types=1);require __DIR__.'/bootstrap.php';require __DIR__.'/checkpoint-queue.php';
function queue_check(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
$d=catalog_v2_db();$ddl=file_get_contents(__DIR__.'/checkpoint-queue-schema.sql');$ddl=str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',$ddl);$d->exec($ddl);
$now=time();$base=['schema'=>2,'action'=>'submit','cycle'=>47,'provider'=>'google_play','lease_token'=>str_repeat('a',64)];$start=microtime(true);
$d->beginTransaction();$requests=[];
for($batch=1;$batch<=40;$batch++){$records=[];for($i=0;$i<50;$i++){$p='com.queue.fixture.g'.($batch*50+$i);$records[$p]=['play'=>['package'=>$p,'checked_at'=>$now],'metadata'=>['title'=>'Queue integrity fixture']];}$requests[]=$r=$base+['batch'=>$batch,'records'=>$records];$reply=checkpoint_queue_enqueue($d,$r,$now);queue_check($reply['state']==='queued'&&$reply['receipt']===null,'Queued work reported saved');}
$d->commit();$acceptSeconds=microtime(true)-$start;
$d->beginTransaction();$first=checkpoint_queue_enqueue($d,$requests[0],$now);$reordered=array_reverse($requests[0],true);queue_check(checkpoint_queue_enqueue($d,$reordered,$now)===$first,'Key order changed identity');$bad=$requests[0];$bad['records']=[];try{checkpoint_queue_enqueue($d,$bad,$now);throw new LogicException('Conflicting content accepted');}catch(DomainException $expected){}$d->commit();
queue_check((int)$d->query('SELECT COUNT(*) FROM pipeline_checkpoint_queue')->fetchColumn()===40,'Retry created duplicate');
$d->beginTransaction();$claim=checkpoint_queue_claim($d,47,'google_play',$now,5);$d->commit();queue_check($claim['request']==json_decode(checkpoint_queue_wire($requests[0]),true),'Payload changed');
$d->beginTransaction();$next=checkpoint_queue_claim($d,47,'google_play',$now+1,5);$d->rollBack();queue_check($next['id']!==$claim['id'],'Unexpired lease stolen');
$d->beginTransaction();$retry=checkpoint_queue_claim($d,47,'google_play',$now+6,5);$d->commit();queue_check($retry['id']===$claim['id']&&$retry['lease_token']!==$claim['lease_token'],'Expired work not recovered');
$d->beginTransaction();try{checkpoint_queue_finish($d,$claim['id'],$claim['lease_token'],['saved'=>50],$now+6);throw new LogicException('Stale writer completed');}catch(RuntimeException $expected){}$d->rollBack();
$d->beginTransaction();checkpoint_queue_finish($d,$retry['id'],$retry['lease_token'],['saved'=>50],$now+7);$d->rollBack();queue_check($d->query('SELECT state FROM pipeline_checkpoint_queue WHERE id=1')->fetchColumn()==='processing','Rollback leaked completion');
$d->beginTransaction();checkpoint_queue_finish($d,$retry['id'],$retry['lease_token'],['saved'=>50],$now+7);$d->commit();
$d->beginTransaction();$r=checkpoint_queue_enqueue($d,$requests[0],$now+8);$d->commit();queue_check($r['state']==='committed'&&$r['receipt']===['saved'=>50],'Replay lost committed receipt');
echo json_encode(['ok'=>true,'accepted_games'=>2000,'batches'=>40,'accept_seconds'=>$acceptSeconds,'duplicates'=>false,'crash_recovery'=>true,'stale_writer_rejected'=>true,'atomic_completion'=>true,'temporary_table_only'=>true]),PHP_EOL;
