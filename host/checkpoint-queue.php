<?php
declare(strict_types=1);
/** Queue storage only. Caller must authorize run/claim and pin the batch in the
 * SAME transaction as enqueue. A queued receipt is never a committed receipt.
 */
function checkpoint_queue_wire(array $request):string {
 $normalize=function(mixed $v)use(&$normalize):mixed{if(!is_array($v))return $v;if(!array_is_list($v))ksort($v,SORT_STRING);foreach($v as &$item)$item=$normalize($item);unset($item);return $v;};
 return json_encode($normalize($request),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}
function checkpoint_queue_enqueue(PDO $d,array $request,?int $now=null):array {
 if(!$d->inTransaction())throw new LogicException('Queue acceptance requires parent authorization transaction');
 if(($request['action']??null)!=='submit'||!is_int($request['cycle']??null)||$request['cycle']<1||!in_array($request['provider']??null,['google_play','steam'],true)||!is_int($request['batch']??null)||$request['batch']<1||!is_string($request['lease_token']??null)||!preg_match('/^[a-f0-9]{64}$/D',$request['lease_token']))throw new InvalidArgumentException('Invalid queued submission identity');
 $wire=checkpoint_queue_wire($request);if(strlen($wire)>6004096)throw new InvalidArgumentException('Queued payload exceeds limit');
 $key=hash('sha256',implode(':',[$request['cycle'],$request['provider'],$request['batch'],$request['lease_token']]));$hash=hash('sha256',$wire);$wire=json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);$now??=time();
 $q=$d->prepare('INSERT INTO pipeline_checkpoint_queue(request_key,payload_hash,cycle_id,provider,payload,accepted_at) VALUES(UNHEX(?),UNHEX(?),?,?,?,?) ON DUPLICATE KEY UPDATE id=id');$q->execute([$key,$hash,$request['cycle'],$request['provider'],$wire,$now]);
 $q=$d->prepare('SELECT id,HEX(payload_hash) payload_hash,state,receipt FROM pipeline_checkpoint_queue WHERE request_key=UNHEX(?) FOR UPDATE');$q->execute([$key]);$row=$q->fetch();
 if(!$row||!hash_equals(strtolower($row['payload_hash']),$hash))throw new DomainException('Conflicting queued batch replay');
 return ['state'=>$row['state']==='done'?'committed':'queued','queue_id'=>(int)$row['id'],'receipt'=>$row['state']==='done'?json_decode($row['receipt'],true,512,JSON_THROW_ON_ERROR):null];
}
/** The coordinator owns a short transaction around allocation. Expired leases
 * are reclaimable; a superseded writer cannot publish its receipt.
 */
function checkpoint_queue_claim(PDO $d,int $cycle,string $provider,int $now,int $leaseSeconds=60):?array {
 if(!$d->inTransaction())throw new LogicException('Queue claim requires transaction');
 if($leaseSeconds<5||$leaseSeconds>300)throw new InvalidArgumentException('Invalid queue lease');
 $q=$d->prepare("SELECT id,payload FROM pipeline_checkpoint_queue WHERE cycle_id=? AND provider=? AND (state='queued' OR (state='processing' AND lease_until<=?)) ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED");$q->execute([$cycle,$provider,$now]);$row=$q->fetch();if(!$row)return null;
 $token=bin2hex(random_bytes(32));$d->prepare("UPDATE pipeline_checkpoint_queue SET state='processing',lease_token=?,lease_until=?,attempts=attempts+1 WHERE id=?")->execute([$token,$now+$leaseSeconds,$row['id']]);
 return ['id'=>(int)$row['id'],'lease_token'=>$token,'request'=>json_decode($row['payload'],true,40,JSON_THROW_ON_ERROR)];
}
function checkpoint_queue_finish(PDO $d,int $id,string $token,array $receipt,int $now):void {
 if(!$d->inTransaction())throw new LogicException('Queue completion must share catalog transaction');
 $q=$d->prepare("UPDATE pipeline_checkpoint_queue SET state='done',payload='',receipt=?,completed_at=?,lease_until=NULL WHERE id=? AND state='processing' AND lease_token=?");$q->execute([json_encode($receipt,JSON_THROW_ON_ERROR),$now,$id,$token]);
 if($q->rowCount()!==1)throw new RuntimeException('Queue lease superseded; rollback catalog writes');
}
/** Retain active-cycle retry receipts. Only completed cycles older than seven
 * days qualify; a bounded deletion keeps maintenance off the intake path. */
function checkpoint_queue_cleanup(PDO $d,int $now):int {
 // The existing cycle cleanup can prune a completed cycle before this retention
 // period ends. Its orphaned done receipts must remain eligible for cleanup.
 $q=$d->prepare("SELECT q.id FROM pipeline_checkpoint_queue q WHERE q.state='done' AND q.completed_at<? AND q.cycle_id<>COALESCE((SELECT active_cycle FROM pipeline_control WHERE id=1),0) AND NOT EXISTS(SELECT 1 FROM pipeline_cycles c WHERE c.id=q.cycle_id AND (c.state<>'done' OR c.completed_at IS NULL OR c.completed_at>=?)) ORDER BY q.completed_at,q.id LIMIT 1000");$q->execute([$now-7*86400,$now-7*86400]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
 if(!$ids)return 0;
 $q=$d->prepare("DELETE FROM pipeline_checkpoint_queue WHERE state='done' AND id IN (".implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);return $q->rowCount();
}
