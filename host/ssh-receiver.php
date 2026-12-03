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
 require '/home/syzondmr/catalog-migration/pipeline-protocol.php';
 if(($request['action']??null)==='transport-health'){
  $paused=(bool)catalog_v2_db()->query('SELECT paused FROM pipeline_control WHERE id=1')->fetchColumn();echo json_encode(['transport'=>'ssh','protocol'=>'catalog-database-v2','paused'=>$paused]);exit;
 }
 // Retired writers must never recreate the deleted SQLite catalogs.
 if($command!=='catalog-database-v2')throw new InvalidArgumentException('Legacy catalog protocol retired');
 echo json_encode(pipeline_authenticated_request($request),JSON_THROW_ON_ERROR);
}catch(InvalidArgumentException|JsonException|DomainException $e){
 // Record the rejecting code location, never the request, credentials or field values.
 error_log('Database catalog rejection: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
 echo '{"error":"Catalog request rejected"}';exit(2);
}
catch(Throwable $e){error_log('Database catalog checkpoint: '.$e->getMessage());echo '{"error":"Catalog checkpoint unavailable"}';exit(75);}
