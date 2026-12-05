<?php
declare(strict_types=1);
require_once __DIR__.'/checkpoint-queue.php';require_once __DIR__.'/pipeline-protocol.php';
class CheckpointQueueFull extends RuntimeException {}
class CheckpointLeaseSuperseded extends InvalidArgumentException {}
/** Authenticate and pin the existing claim; no catalog writes on the intake path. */
function pipeline_accept_queued_play(array $request):array {
 if(($request['schema']??null)!==2||($request['action']??null)!=='submit'||($request['provider']??null)!=='google_play'||($request['async_accept']??null)!==true)throw new InvalidArgumentException('Unsupported asynchronous submission');
 // Storage identity validation happens before entering SQL with caller-controlled IDs.
 if(!is_int($request['cycle']??null)||!is_int($request['batch']??null)||!is_string($request['lease_token']??null)||!preg_match('/^[a-f0-9]{64}$/D',$request['lease_token'])||!is_array($request['records']??null)||!is_array($request['deferred']??[]))throw new InvalidArgumentException('Invalid queued submission');
 $d=catalog_v2_db();$result=v2_atomic($d,function()use($d,$request){
  pipeline_authorize_run($request,true);
  $q=$d->prepare("SELECT * FROM pipeline_batches WHERE id=? AND cycle_id=? AND provider='google_play' FOR UPDATE");$q->execute([$request['batch'],$request['cycle']]);$batch=$q->fetch();
  if(!$batch)throw new InvalidArgumentException('Queue claim does not exist');
  if(!hash_equals($batch['lease_token'],$request['lease_token']))throw new CheckpointLeaseSuperseded('Queue claim was reassigned');
  if($batch['state']==='done'){
   // Queued retries use canonical object-key ordering, including after drain.
   // Old synchronous receipts retain their original payload-hash contract.
   $key=hash('sha256',implode(':',[$request['cycle'],$request['provider'],$request['batch'],$request['lease_token']]));
   $q=$d->prepare('SELECT HEX(payload_hash) payload_hash,state,receipt FROM pipeline_checkpoint_queue WHERE request_key=UNHEX(?)');$q->execute([$key]);$queued=$q->fetch();
   if(!$queued)return pipeline_request($request);
   if(!hash_equals(strtolower($queued['payload_hash']),hash('sha256',checkpoint_queue_wire($request))))throw new DomainException('Conflicting queued batch replay');
   if($queued['state']!=='done')throw new RuntimeException('Batch and queue receipt disagree');
   return json_decode($queued['receipt'],true,512,JSON_THROW_ON_ERROR);
  }
  if(!in_array($batch['state'],['leased','queued'],true))throw new InvalidArgumentException('Invalid queue claim state');
  $ids=json_decode($batch['game_ids'],true,512,JSON_THROW_ON_ERROR);$marks=implode(',',array_fill(0,count($ids),'?'));
  $q=$d->prepare("SELECT package FROM games WHERE platform='mobile' AND id IN ($marks)");$q->execute($ids);$packages=$q->fetchAll(PDO::FETCH_COLUMN);
  if(count($packages)!==count($ids))throw new RuntimeException('Claim identity changed');
  pipeline_validate_outcomes('google_play',$packages,array_keys($request['records']),$request['deferred']??[]);
  if($request['records'])pipeline_validate_play_coverage($request['records'],array_keys($request['records']));
  // Bound the queue this drainer can process. Superseded-cycle payloads are
  // preserved for recovery, but cannot consume the active cycle's capacity.
  // Concurrent admissions may overshoot by at most the number of intake requests.
  if($batch['state']==='leased'){
   $q=$d->prepare("SELECT COUNT(*) FROM pipeline_checkpoint_queue WHERE cycle_id=? AND provider=? AND state IN ('queued','processing')");$q->execute([$request['cycle'],$request['provider']]);
   if((int)$q->fetchColumn()>=2000){
    // A valid owner is actively retrying a fully validated payload. Keep its
    // lease alive while intake is full; commit before reporting backpressure.
    $d->prepare('UPDATE pipeline_batches SET lease_until=GREATEST(lease_until,?) WHERE id=?')->execute([time()+600,$request['batch']]);
    return ['state'=>'capacity_wait'];
   }
  }
  $accepted=checkpoint_queue_enqueue($d,$request);
  $d->prepare("UPDATE pipeline_batches SET state='queued' WHERE id=?")->execute([$request['batch']]);
  return ['state'=>'queued','cycle'=>$request['cycle'],'batch'=>$request['batch'],'queue_id'=>$accepted['queue_id']];
 });
 if(($result['state']??null)==='capacity_wait')throw new CheckpointQueueFull('Queue backlog at high water');
 return $result;
}
/** Accepted queue identity is durable authority. New admissions need the CURRENT
 * GitHub ticket; already accepted work survives run rotation. Pause/stage checks
 * stay locked for the entire catalog transaction. Completion and writes commit together.
 */
function pipeline_drain_queued_play(?int $now=null):array {
 $now??=time();$d=catalog_v2_db();
 $claim=v2_atomic($d,function()use($d,$now){
  $control=$d->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1 LOCK IN SHARE MODE')->fetch();
  if(!$control||(int)$control['paused']||$control['active_cycle']===null)return null;
  $cycle=(int)$control['active_cycle'];$q=$d->prepare('SELECT state FROM pipeline_cycles WHERE id=?');$q->execute([$cycle]);if($q->fetchColumn()!=='play')return null;
  return checkpoint_queue_claim($d,$cycle,'google_play',$now,60);
 });
 if(!$claim)return ['state'=>'idle'];
 return v2_atomic($d,function()use($d,$claim){
  $request=$claim['request'];
  $q=$d->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1 LOCK IN SHARE MODE');$control=$q->fetch();
  if(!$control||(int)$control['paused']||(int)$control['active_cycle']!==$request['cycle'])throw new RuntimeException('Queued writes paused or cycle changed');
  pipeline_require_active($request['cycle'],'google_play');
  // Intake also locks batch before queue: maintain that order on retries.
  $q=$d->prepare("SELECT lease_token FROM pipeline_batches WHERE id=? AND cycle_id=? AND provider='google_play' FOR UPDATE");$q->execute([$request['batch'],$request['cycle']]);$batchToken=$q->fetchColumn();
  if(!is_string($batchToken)||!hash_equals($batchToken,$request['lease_token']))throw new RuntimeException('Queued batch ownership changed');
  // Lock/fence the queue row BEFORE touching canonical data; expired old workers cannot write.
  $q=$d->prepare("SELECT state,lease_token FROM pipeline_checkpoint_queue WHERE id=? FOR UPDATE");$q->execute([$claim['id']]);$row=$q->fetch();
  if(!$row||$row['state']!=='processing'||!hash_equals($row['lease_token'],$claim['lease_token']))throw new RuntimeException('Queue lease superseded');
  $receipt=pipeline_request($request);
  checkpoint_queue_finish($d,$claim['id'],$claim['lease_token'],$receipt,time());
  return ['state'=>'committed','queue_id'=>$claim['id'],'receipt'=>$receipt];
 });
}
