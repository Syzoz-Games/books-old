<?php
declare(strict_types=1);
// Temporary authenticated test endpoint. Never routes to the production database.
ini_set('display_errors','0');header('Content-Type: application/json');header('Cache-Control: no-store');
try{
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new InvalidArgumentException('POST required');
 $raw=file_get_contents('php://input',false,null,0,6004097);if($raw===false||strlen($raw)>6004096)throw new InvalidArgumentException('Size');
 $body=json_decode($raw,true,40,JSON_THROW_ON_ERROR);
 $root='/home/syzondmr/catalog-capacity-isolated';
 $permit=json_decode(file_get_contents($root.'/test-permit.json'),true,32,JSON_THROW_ON_ERROR);
 $auth=json_decode(file_get_contents('/home/syzondmr/steam-catalog/private.json'),true,32,JSON_THROW_ON_ERROR);
 if(time()>$permit['expires']||!is_string($body['token']??null)||!hash_equals($auth['upload_token'],$body['token'])||!is_string($body['nonce']??null)||!hash_equals($permit['nonce'],$body['nonce'])){http_response_code(403);echo '{"error":"Forbidden"}';exit;}
 require $root.'/checkpoint-queue-integration.php';$d=catalog_v2_db();
 if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
 $action=$body['action']??'';
 if($action==='fixtures')$reply=['requests'=>json_decode(file_get_contents($root.'/test-requests.json'),true,512,JSON_THROW_ON_ERROR)];
 elseif($action==='accept'){
  $r=$body['request']??null;if(!is_array($r)||($r['cycle']??null)!==9000001)throw new InvalidArgumentException('Fixture cycle required');
  if(!is_int($r['batch']??null)||$r['batch']<1||$r['batch']>100)throw new InvalidArgumentException('Fixture batch required');
  $expected=json_decode(file_get_contents($root.'/fixtures/'.$r['batch'].'.json'),true,512,JSON_THROW_ON_ERROR);
  if(!$expected||checkpoint_queue_wire($r)!==checkpoint_queue_wire($expected))throw new InvalidArgumentException('Exact fixture required');
  $reply=pipeline_accept_queued_play($r);if($reply['state']==='queued')http_response_code(202);
 }elseif($action==='status'){
  $states=$d->query('SELECT state,COUNT(*) n FROM pipeline_checkpoint_queue GROUP BY state')->fetchAll(PDO::FETCH_KEY_PAIR);
  $saved=(int)$d->query("SELECT COUNT(*) FROM games g JOIN game_metrics m ON m.game_id=g.id JOIN game_details x ON x.game_id=g.id JOIN install_history_state h ON h.game_id=g.id WHERE g.title='Saved via durable queue' AND m.installs=123 AND m.rating_count=47 AND x.version='2.0' AND h.first_observed_at=g.release_ts AND g.release_basis='recorded'")->fetchColumn();
  $reply=['states'=>$states,'saved_games_verified'=>$saved,'ready'=>pipeline_stage_status(9000001,'google_play')['ready']];
 }else throw new InvalidArgumentException('Test action');
 echo json_encode($reply,JSON_THROW_ON_ERROR);
}catch(InvalidArgumentException|JsonException|DomainException $e){http_response_code(422);echo '{"error":"Invalid fixture"}';}
catch(Throwable $e){error_log('Queue capacity test: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());http_response_code(503);echo '{"error":"Test temporarily unavailable"}';}
