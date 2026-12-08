<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/checkpoint-queue-integration.php';require __DIR__.'/checkpoint-slots.php';
$options=getopt('',['seconds:','worker:']);$seconds=filter_var($options['seconds']??3600,FILTER_VALIDATE_INT);
if($seconds===false||$seconds<5||$seconds>3600)throw new InvalidArgumentException('Invalid drain lifetime');
$worker=filter_var($options['worker']??0,FILTER_VALIDATE_INT);if($worker===false||$worker<0||$worker>7)throw new InvalidArgumentException('Invalid saver slot');
$singleton=fopen(__DIR__.'/checkpoint-drain-'.$worker.'.lock','c');if(!$singleton||!flock($singleton,LOCK_EX|LOCK_NB))exit;
catalog_v2_db()->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$deadline=hrtime(true)/1e9+$seconds;$saved=0;$errors=0;$started=time();$lastProgress=null;$nextHeartbeat=0;$nextCleanup=time()+60;
$heartbeat=function(string $state)use(&$saved,&$errors,&$lastProgress,$started,$worker):void{
 $status=['worker'=>$worker,'pid'=>getmypid(),'state'=>$state,'started_at'=>$started,'checked_at'=>time(),'last_progress_at'=>$lastProgress,'committed'=>$saved,'retry_errors'=>$errors];
 $path=__DIR__.'/checkpoint-queue-status-'.$worker.'.json';$temporary=$path.'.'.getmypid().'.tmp';
 if(file_put_contents($temporary,json_encode($status,JSON_THROW_ON_ERROR))===false||!rename($temporary,$path))throw new RuntimeException('Queue heartbeat unavailable');
};
try{while(hrtime(true)/1e9<$deadline){
 if(time()>=$nextHeartbeat){$heartbeat('running');$nextHeartbeat=time()+15;}
 if($worker===0&&time()>=$nextCleanup){try{checkpoint_queue_cleanup(catalog_v2_db(),time());}catch(Throwable $e){$errors++;error_log('Queue cleanup: '.get_class($e));}$nextCleanup=time()+60;}
 $slot=checkpoint_acquire_slot(__DIR__,8);if(!$slot){usleep(100000);continue;}
 try{$r=pipeline_drain_queued_play();if($r['state']==='committed'){$saved++;$lastProgress=time();}}
 catch(Throwable $e){$errors++;error_log('Queue drain: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());$r=['state'=>'retry'];}
 finally{checkpoint_release_slot($slot);}
 if($r['state']==='idle')usleep(1000000);elseif($r['state']==='retry')usleep(500000);else usleep(25000);
 // The short yield after a save lets synchronous discovery/claim requests
 // acquire the shared writer slot instead of starving behind a busy drainer.
}
 try{if($worker===0)checkpoint_queue_cleanup(catalog_v2_db(),time());}catch(Throwable $e){$errors++;error_log('Queue cleanup: '.get_class($e));}
}finally{try{$heartbeat('stopped');}finally{flock($singleton,LOCK_UN);fclose($singleton);}}
echo json_encode(['committed'=>$saved,'retry_errors'=>$errors,'checked_at'=>time()]),PHP_EOL;
