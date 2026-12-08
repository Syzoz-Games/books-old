<?php
declare(strict_types=1);
// Authenticated worker-only endpoint. No shell, controller or arbitrary SQL access.
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
header('X-Syzoz-Checkpoint: 2');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);header('Allow: POST');echo '{"error":"POST required"}';exit;}
if((int)($_SERVER['CONTENT_LENGTH']??0)>6004096){http_response_code(413);echo '{"error":"Payload too large"}';exit;}
$slot=null;$connection=null;$status=200;$reply=[];
try{
 $raw=file_get_contents('php://input',false,null,0,6004097);
 if($raw===false||strlen($raw)>6004096){http_response_code(413);echo '{"error":"Payload too large"}';exit;}
 $envelope=json_decode($raw,true,40,JSON_THROW_ON_ERROR);
 $cfg=json_decode(file_get_contents('/home/syzondmr/steam-catalog/private.json'),true,32,JSON_THROW_ON_ERROR);
 if(!is_array($envelope)||!is_string($envelope['token']??null)||strlen($cfg['upload_token']??'')<32||!hash_equals($cfg['upload_token'],$envelope['token'])){http_response_code(403);echo '{"error":"Forbidden"}';exit;}
 $request=$envelope['request']??null;if(!is_array($request))throw new InvalidArgumentException('Invalid request');
 // Disabled until schema, drainer and compatible workers are verified/deployed.
 $queueSubmission=($request['action']??null)==='submit'&&($request['provider']??null)==='google_play'&&($request['async_accept']??null)===true&&is_file('/home/syzondmr/catalog-migration/checkpoint-queue.enabled');
 require '/home/syzondmr/catalog-migration/checkpoint-slots.php';
 require '/home/syzondmr/catalog-migration/checkpoint-routing.php';
 require '/home/syzondmr/catalog-migration/checkpoint-batch.php';
 $batchItems=($request['action']??null)==='checkpoint-batch'?checkpoint_batch_requests($request):null;
 $readOnly=$batchItems!==null?!array_filter($batchItems,fn($item)=>!checkpoint_is_read_only($item)):checkpoint_is_read_only($request);
 // Eight admitted writers; transactional rollback/retry protects conflicting batches.
 // Busy requests return immediately; all waiting occurs on GitHub.
 if(!$queueSubmission&&!$readOnly&&!checkpoint_is_run_binding($request)&&($request['action']??null)!=='transport-health'){
  $slot=checkpoint_acquire_slot('/home/syzondmr/catalog-migration',8);
  if($slot===null){http_response_code(503);header('Retry-After: 2');echo '{"error":"Checkpoint busy"}';exit;}
 }
 // Reads and durable queue intake also open PDO connections. Leave headroom
 // below the account's 50-connection limit for the site, drainer and controller.
 $connection=checkpoint_acquire_slot('/home/syzondmr/catalog-migration',24,'connection');
 if($connection===null){http_response_code(503);header('Retry-After: 2');echo '{"error":"Checkpoint busy"}';exit;}
 require '/home/syzondmr/catalog-migration/pipeline-protocol.php';
 catalog_v2_db()->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
 if($batchItems!==null){pipeline_authorize_run($request,false);$reply=checkpoint_run_batch($batchItems,fn($item)=>pipeline_authenticated_request($item));}
 elseif(($request['action']??null)==='transport-health'){$reply=['transport'=>'https','protocol'=>'catalog-database-v2','write_capacity'=>8,'connection_capacity'=>24,'discovery_batch_items'=>100,'paused'=>(bool)catalog_v2_db()->query('SELECT paused FROM pipeline_control WHERE id=1')->fetchColumn()];}
 elseif($queueSubmission){require '/home/syzondmr/catalog-migration/checkpoint-queue-integration.php';$reply=pipeline_accept_queued_play($request);if($reply['state']==='queued')$status=202;}
 else $reply=pipeline_authenticated_request($request);
}catch(CheckpointLeaseSuperseded $e){
 // Expected lease race: do not accept stale data, but let the worker continue
 // its other partitions instead of treating this as a malformed submission.
 $status=409;$reply=['error'=>'Checkpoint lease superseded'];
}catch(CheckpointQueueFull $e){
 // Known backpressure is a retryable capacity wait, not an application failure.
 // No acceptance receipt was issued and the exact payload remains retryable.
 $status=503;header('Retry-After: 2');$reply=['error'=>'Checkpoint busy'];
}catch(InvalidArgumentException|JsonException|DomainException $e){
 error_log('Catalog HTTPS rejection: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());$status=422;$reply=['error'=>'Catalog request rejected'];
}catch(Throwable $e){
 $databaseCode=$e instanceof PDOException?' sqlstate='.preg_replace('/[^A-Z0-9]/','',(string)$e->getCode()).' driver='.(int)($e->errorInfo[1]??0):'';
 error_log('Catalog HTTPS unavailable: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine().$databaseCode);$status=503;header('Retry-After: 2');$reply=['error'=>'Catalog checkpoint unavailable'];
}finally{if(is_resource($connection))checkpoint_release_slot($connection);if(is_resource($slot))checkpoint_release_slot($slot);}
http_response_code($status);echo json_encode($reply,JSON_THROW_ON_ERROR);
