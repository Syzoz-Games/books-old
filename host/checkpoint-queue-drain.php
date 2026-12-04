<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/checkpoint-queue-integration.php';require __DIR__.'/checkpoint-slots.php';
$singleton=fopen(__DIR__.'/checkpoint-drain.lock','c');if(!$singleton||!flock($singleton,LOCK_EX|LOCK_NB))exit;
$deadline=microtime(true)+55;$saved=0;$errors=0;
try{while(microtime(true)<$deadline){
 $slot=checkpoint_acquire_slot(__DIR__,1);if(!$slot){usleep(100000);continue;}
 try{$r=pipeline_drain_queued_play();if($r['state']==='committed')$saved++;}
 catch(Throwable $e){$errors++;error_log('Queue drain: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());$r=['state'=>'retry'];}
 finally{checkpoint_release_slot($slot);}
 if($r['state']==='idle')usleep(250000);elseif($r['state']==='retry')usleep(500000);else usleep(25000);
 // The short yield after a save lets synchronous discovery/claim requests
 // acquire the shared writer slot instead of starving behind a busy drainer.
}
 try{checkpoint_queue_cleanup(catalog_v2_db(),time());}catch(Throwable $e){$errors++;error_log('Queue cleanup: '.get_class($e));}
}finally{flock($singleton,LOCK_UN);fclose($singleton);}
echo json_encode(['committed'=>$saved,'retry_errors'=>$errors,'checked_at'=>time()]),PHP_EOL;
