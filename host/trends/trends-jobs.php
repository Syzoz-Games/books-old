<?php
declare(strict_types=1);
require_once __DIR__.'/trends-flow-cache.php';
function v2_trends_job_write(string $path,array $value):void {
 $temp=tempnam(dirname($path),'state-');if($temp===false)throw new RuntimeException('Cannot save analysis state');
 try{chmod($temp,0600);if(file_put_contents($temp,json_encode($value,JSON_THROW_ON_ERROR))===false||!rename($temp,$path))throw new RuntimeException('Cannot save analysis state');}finally{if(is_file($temp))unlink($temp);}
}
function v2_trends_job_read(string $path):array {
 if(!is_file($path))return [];$value=json_decode((string)file_get_contents($path),true);return is_array($value)?$value:[];
}
function v2_trends_job_status(string $id,array $plan,bool $retry=false):array {
 if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Invalid analysis');
 $compiled=v2_trends_compile($plan,time());$generation=v2_trends_generation($compiled);$mapping=v2_trends_mapping_generation();
 $root=__DIR__.'/trends-plans';$path=$root.'/'.$id.'.status.json';$state=v2_trends_job_read($path);
 $saved=v2_trends_job_read($root.'/'.$id.'.json');
 // A completed job owns a result ID. Source generations cannot invalidate its pages.
 $flowId=(int)($state['flow_id']??0);
 $found=$flowId>0?v2_query('SELECT id,created_at FROM trend_flow_state WHERE id=? AND signature=UNHEX(?) AND index_version=2',[$flowId,$compiled['signature']])->fetch():false;
 if(!$found&&$retry&&empty($saved['fresh']))$found=v2_query('SELECT id,created_at FROM trend_flow_state WHERE signature=UNHEX(?) AND index_version=2 AND created_at>=? ORDER BY id DESC LIMIT 1',[$compiled['signature'],time()-86400])->fetch();
 if($found){
  $ready=['state'=>'ready','stage'=>'Ready','id'=>$id,'percent'=>100,'at'=>time(),'flow_id'=>(int)$found['id'],'snapshot_at'=>(int)$found['created_at'],'refreshing'=>false];
  if($retry)v2_trends_job_write($path,$ready);
  return $ready;
 }
 if(($state['state']??null)!=='ready')$state['percent']=null;
 if(!$retry){
  // Status/results are reads: never launch work or rewrite job state here.
  {
   if(($state['state']??'')==='error')return $state+['id'=>$id];
   if(in_array($state['state']??'',['starting','running'],true)){
    $last=v2_trends_job_read($root.'/launch.json');
    if(($last['id']??null)===$id){
     $probe=is_file($root.'/worker.lock')?fopen($root.'/worker.lock','r'):false;
     $busy=false;if($probe){$busy=!flock($probe,LOCK_EX|LOCK_NB);fclose($probe);}
     if($busy||time()-(int)($state['at']??0)<=10)return $state+['id'=>$id];
    }
    return ['state'=>'error','stage'=>'Analysis stopped before finishing. Start again to retry.','id'=>$id,'percent'=>null];
   }
  }
  return ['state'=>'idle','stage'=>'Run this analysis to prepare results.','id'=>$id,'percent'=>null];
 }
 $launch=fopen($root.'/launch.lock','c');if(!$launch)throw new RuntimeException('Unable to schedule analysis');
 try{
  if(!flock($launch,LOCK_EX|LOCK_NB))return ['state'=>'starting','stage'=>'Waiting for analysis slot','id'=>$id,'percent'=>null,'at'=>time()];
  $worker=fopen($root.'/worker.lock','c');if(!$worker)throw new RuntimeException('Unable to check analysis slot');
  try{$available=flock($worker,LOCK_EX|LOCK_NB);}finally{fclose($worker);}
  if(!$available){
   if(($state['state']??'')==='running')return $state+['id'=>$id];
   return ['state'=>'starting','stage'=>'Waiting for analysis slot','id'=>$id,'percent'=>null,'at'=>time()];
  }
  if(!$retry&&($state['generation']??null)===$generation&&in_array($state['state']??'',['running','starting'],true)&&time()-(int)($state['at']??0)>10){$state=['state'=>'error','stage'=>'Analysis stopped before finishing. Start again to retry.','percent'=>null,'at'=>time(),'generation'=>$generation];v2_trends_job_write($path,$state);return $state+['id'=>$id];}
  $last=v2_trends_job_read($root.'/launch.json');if(time()-(int)($last['at']??0)<2)return ['state'=>'starting','stage'=>'Starting analysis','id'=>$id,'percent'=>null,'at'=>time()];
  $state=['state'=>'starting','stage'=>'Preparing database results','percent'=>null,'at'=>time(),'generation'=>$generation];
  v2_trends_job_write($path,$state);v2_trends_job_write($root.'/launch.json',['at'=>time(),'id'=>$id]);
  // One finite worker, shared across viewers. Configuration/state files contain no game data.
  $cmd='/usr/bin/nohup /usr/bin/flock -n '.escapeshellarg($root.'/worker.lock').' /usr/bin/nice -n 10 /usr/local/bin/php -d display_errors=stderr '.escapeshellarg(__DIR__.'/trends-job-worker.php').' '.escapeshellarg($id);
  $mask=umask(0077);try{exec($cmd.' >'.escapeshellarg($root.'/'.$id.'.log').' 2>&1 </dev/null &');}finally{umask($mask);}
  return $state+['id'=>$id];
 }finally{flock($launch,LOCK_UN);fclose($launch);}
}
