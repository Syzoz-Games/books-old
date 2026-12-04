<?php
declare(strict_types=1);
require __DIR__.'/checkpoint-batch.php';require __DIR__.'/checkpoint-routing.php';
function check_batch(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
$base=['schema'=>2,'cycle'=>47,'provider'=>'google_play'];
$outer=$base+['action'=>'checkpoint-batch','github'=>['run_id'=>'99','sha'=>str_repeat('a',40),'attempt'=>1],'dispatch_token'=>str_repeat('b',64)];
$read=$base+['action'=>'discovery-known','packages'=>['com.example.a']];
$write=$base+['action'=>'discovery-page','page'=>0,'content_hash'=>str_repeat('a',64),'total'=>1];
$items=checkpoint_batch_requests($outer+['requests'=>[$read,$write]]);
check_batch($items[0]['github']===$outer['github'],'Run identity lost');
check_batch(checkpoint_is_read_only($items[0])&&!checkpoint_is_read_only($items[1]),'Writer classification lost');
foreach([[],array_fill(0,101,$read),[$read+['github'=>[]]],[$read+['dispatch_token'=>'bad']],[$read+['token'=>'bad']],[array_replace($read,['cycle'=>48])],[array_replace($read,['provider'=>'steam'])],[array_replace($read,['action'=>'claim'])],[array_replace($read,['action'=>'checkpoint-batch'])],array_fill(0,11,$base+['action'=>'discovery-submit'])] as $bad){$caught=false;try{checkpoint_batch_requests($outer+['requests'=>$bad]);}catch(InvalidArgumentException $e){$caught=true;}check_batch($caught,'Unsafe batch accepted');}
$calls=0;$clock=0.;
$result=checkpoint_run_batch(array_fill(0,4,$read),function($r)use(&$calls,&$clock){$calls++;if($calls===2)throw new InvalidArgumentException('secret');if($calls===3)$clock=6;return ['ok'=>true];},function()use(&$clock){return $clock;});
check_batch(array_column($result['results'],'status')===['ok','rejected','ok','busy'],'Independent results/deadline lost');
check_batch(!str_contains(json_encode($result),'secret'),'Error body leaked');
echo json_encode(['ok'=>true,'bounded_members'=>100,'bounded_saves'=>10,'identity_pinned'=>true,'independent_errors'=>true,'deadline_preserves_unprocessed'=>true]),PHP_EOL;
