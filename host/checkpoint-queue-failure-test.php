<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/checkpoint-queue-integration.php';$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
function failure_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$request=json_decode(file_get_contents(__DIR__.'/fixtures/1.json'),true,512,JSON_THROW_ON_ERROR);
$package=array_key_first($request['records']);
v2_atomic($d,function()use($d,$package,$request){
 $key=hash('sha256',implode(':',[$request['cycle'],$request['provider'],$request['batch'],$request['lease_token']]));
 $d->prepare('DELETE FROM pipeline_checkpoint_queue WHERE request_key=UNHEX(?)')->execute([$key]);
 $d->exec("UPDATE pipeline_batches SET state='leased',payload_hash=NULL,receipt=NULL,completed_at=NULL WHERE id=1");
 $d->prepare("UPDATE games SET title='Before failed write',catalog_checked_at=0 WHERE package=?")->execute([$package]);
});
$accepted=pipeline_accept_queued_play($request);failure_check($accepted['state']==='queued','No durable receipt');
$d->exec("CREATE TRIGGER queue_failure_fixture BEFORE UPDATE ON pipeline_batches FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected transient writer failure'");
try{
 $failed=false;try{pipeline_drain_queued_play();}catch(PDOException $e){$failed=$e->getCode()==='45000';}
 failure_check($failed,'Injected database failure not exercised');
 $q=$d->prepare('SELECT title FROM games WHERE package=?');$q->execute([$package]);failure_check($q->fetchColumn()==='Before failed write','Catalog write escaped failed receipt transaction');
 $q=$d->prepare('SELECT state FROM pipeline_checkpoint_queue WHERE id=?');$q->execute([$accepted['queue_id']]);failure_check($q->fetchColumn()==='processing','Accepted work disappeared after failure');
 failure_check($d->query('SELECT state FROM pipeline_batches WHERE id=1')->fetchColumn()==='queued','Failed write reported committed');
}finally{$d->exec('DROP TRIGGER queue_failure_fixture');}
failure_check(pipeline_drain_queued_play(time()+61)['state']==='committed','Transient failure did not recover after lease expiry');
$q=$d->prepare('SELECT title FROM games WHERE package=?');$q->execute([$package]);failure_check($q->fetchColumn()==='Saved via durable queue','Recovered record missing');
echo json_encode(['injected_database_failure'=>true,'catalog_receipt_atomic'=>true,'accepted_work_preserved'=>true,'retry_after_lease_expiry'=>true]),PHP_EOL;
