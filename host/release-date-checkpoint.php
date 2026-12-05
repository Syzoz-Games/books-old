<?php
declare(strict_types=1);
ini_set('display_errors','0');header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Syzoz-Checkpoint: 2');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);header('Allow: POST');echo '{"error":"POST required"}';exit;}
$slot=null;$connection=null;$status=200;$reply=[];
try{
 $raw=file_get_contents('php://input',false,null,0,128001);
 if($raw===false||strlen($raw)>128000){http_response_code(413);echo '{"error":"Payload too large"}';exit;}
 $envelope=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
 $cfg=json_decode(file_get_contents('/home/syzondmr/steam-catalog/private.json'),true,32,JSON_THROW_ON_ERROR);
 if(!is_array($envelope)||!is_string($envelope['token']??null)||strlen($cfg['upload_token']??'')<32||!hash_equals($cfg['upload_token'],$envelope['token'])){http_response_code(403);echo '{"error":"Forbidden"}';exit;}
 if(!is_array($envelope['request']??null))throw new InvalidArgumentException('Invalid release request');
 require '/home/syzondmr/catalog-migration/checkpoint-slots.php';
 $slot=checkpoint_acquire_slot('/home/syzondmr/catalog-migration',1);
 if($slot===null){http_response_code(503);header('Retry-After: 2');echo '{"error":"Checkpoint busy"}';exit;}
 $connection=checkpoint_acquire_slot('/home/syzondmr/catalog-migration',24,'connection');
 if($connection===null){http_response_code(503);header('Retry-After: 2');echo '{"error":"Checkpoint busy"}';exit;}
 require '/home/syzondmr/catalog-migration/release-backfill.php';
 $reply=release_backfill_request($envelope['request']);
}catch(InvalidArgumentException|DomainException|JsonException $e){$status=422;$reply=['error'=>'Release request rejected'];error_log('Release checkpoint rejected: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
}catch(Throwable $e){$status=503;header('Retry-After: 2');$reply=['error'=>'Release checkpoint unavailable'];error_log('Release checkpoint unavailable: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
}finally{if(is_resource($connection))checkpoint_release_slot($connection);if(is_resource($slot))checkpoint_release_slot($slot);}
http_response_code($status);echo json_encode($reply,JSON_THROW_ON_ERROR);
