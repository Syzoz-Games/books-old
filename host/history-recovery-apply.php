<?php
declare(strict_types=1);
require_once __DIR__.'/history-append.php';
if(PHP_SAPI!=='cli')throw new LogicException('CLI only');
$path=$argv[1]??'';$hash=$argv[2]??'';if(!preg_match('/^[a-f0-9]{64}$/D',$hash)||!hash_equals($hash,hash_file('sha256',$path)))throw new InvalidArgumentException('Reviewed plan hash mismatch');
$f=fopen($path,'r');$counts=['saved_observations'=>0,'existing_observations'=>0];
while(($line=fgets($f))!==false){$r=json_decode($line,true,512,JSON_THROW_ON_ERROR);$result=v2_history_append_observations([['package'=>$r['package'],'revision'=>$r['observed_at'],'points'=>[['observed_at'=>$r['observed_at'],'total_installs'=>$r['total_installs'],'period'=>1]]]]);foreach($counts as $key=>$n)$counts[$key]+=$result[$key];}
echo json_encode($counts+['plan_sha256'=>$hash]),"\n";
