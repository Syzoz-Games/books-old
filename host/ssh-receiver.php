<?php
declare(strict_types=1);
// Installed as the existing restricted SSH key's forced command. Never executes shell input.
if(PHP_SAPI!=='cli')exit(1);
ini_set('display_errors','0');
try{
 $command=$_SERVER['SSH_ORIGINAL_COMMAND']??getenv('SSH_ORIGINAL_COMMAND')?:'';
 if(!in_array($command,['catalog-database-v2','steam-catalog-v1'],true))throw new InvalidArgumentException('Invalid command');
 $raw=stream_get_contents(STDIN,6004097);if(strlen($raw)>6004096)throw new InvalidArgumentException('Payload too large');
 $envelope=json_decode($raw,true,40,JSON_THROW_ON_ERROR);
 if(!is_array($envelope)||array_is_list($envelope))throw new InvalidArgumentException('Invalid envelope');
 $cfg=json_decode(file_get_contents('/home/syzondmr/steam-catalog/private.json'),true,32,JSON_THROW_ON_ERROR);
 if(!is_string($envelope['token']??null)||strlen($cfg['upload_token']??'')<32||!hash_equals($cfg['upload_token'],$envelope['token']))throw new InvalidArgumentException('Forbidden');
 $request=$envelope['request']??null;if(!is_array($request))throw new InvalidArgumentException('Invalid request');
 require '/home/syzondmr/catalog-migration/checkpoint-batch.php';
 require '/home/syzondmr/catalog-migration/checkpoint-routing.php';
 require '/home/syzondmr/catalog-migration/checkpoint-slots.php';
 $batchItems=($request['action']??null)==='checkpoint-batch'?checkpoint_batch_requests($request):null;
 $readOnly=$batchItems!==null?!array_filter($batchItems,fn($item)=>!checkpoint_is_read_only($item)):checkpoint_is_read_only($request);
 // Share HTTPS capacity locks: recovery must not bypass database limits.
 if(!$readOnly&&!checkpoint_is_run_binding($request)&&($request['action']??null)!=='transport-health'){
  $slot=checkpoint_acquire_slot('/home/syzondmr/catalog-migration',8);
  if($slot===null)throw new RuntimeException('Checkpoint busy');
 }
 $connection=checkpoint_acquire_slot('/home/syzondmr/catalog-migration',24,'connection');
 if($connection===null)throw new RuntimeException('Checkpoint busy');
 require '/home/syzondmr/catalog-migration/pipeline-protocol.php';
 catalog_v2_db()->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
 if(($request['action']??null)==='transport-health'){
  $paused=(bool)catalog_v2_db()->query('SELECT paused FROM pipeline_control WHERE id=1')->fetchColumn();echo json_encode(['transport'=>'ssh','protocol'=>'catalog-database-v2','paused'=>$paused]);exit;
 }
 // Retired writers must never recreate the deleted SQLite catalogs.
 if($command!=='catalog-database-v2')throw new InvalidArgumentException('Legacy catalog protocol retired');
 if($batchItems!==null){
  pipeline_authorize_run($request,false);
  $reply=checkpoint_run_batch($batchItems,fn($item)=>pipeline_authenticated_request($item));
 }else $reply=pipeline_authenticated_request($request);
 echo json_encode($reply,JSON_THROW_ON_ERROR);
}catch(InvalidArgumentException|JsonException|DomainException $e){
 // Record the rejecting code location, never the request, credentials or field values.
 error_log('Database catalog rejection: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
 echo '{"error":"Catalog request rejected"}';exit(2);
}
catch(Throwable $e){error_log('Database catalog checkpoint: '.$e->getMessage());echo '{"error":"Catalog checkpoint unavailable"}';exit(75);}
