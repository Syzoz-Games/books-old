<?php
declare(strict_types=1);require_once __DIR__.'/bootstrap.php';
/** Small batches only; never prune active cycles, recent receipts or unresolved observations. */
function pipeline_prune_completed(float $seconds=3.0,int $limit=1000):array {
 if($seconds<=0||$seconds>10||$limit<1||$limit>1000)throw new InvalidArgumentException('Invalid cleanup bounds');$d=catalog_v2_db();$deadline=microtime(true)+$seconds;$deleted=0;$cycles=0;
 $recent=$d->query("SELECT id FROM pipeline_cycles WHERE state='done' ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);if(count($recent)<2)return ['deleted_rows'=>0,'deleted_cycles'=>0];$cut=min(array_map('intval',$recent));
 $tables=['pipeline_discovery_retry_receipts','pipeline_index_items','pipeline_discovery_pages','pipeline_batches','pipeline_ranking_receipts','pipeline_discovery_plans','pipeline_runs','pipeline_index_runs','pipeline_stages','pipeline_owner_runs'];
 while(microtime(true)<$deadline){
  $q=$d->prepare("SELECT c.id FROM pipeline_cycles c WHERE c.state='done' AND c.id<? AND c.id<>COALESCE((SELECT active_cycle FROM pipeline_control WHERE id=1),0) AND NOT EXISTS(SELECT 1 FROM pipeline_owner_runs o WHERE o.cycle_id=c.id AND o.source_cycle IS NULL AND o.completed_at>=?) AND NOT EXISTS(SELECT 1 FROM pipeline_owner_runs r WHERE r.source_cycle=c.id AND (r.cycle_id>=? OR r.cycle_id=COALESCE((SELECT active_cycle FROM pipeline_control WHERE id=1),0))) ORDER BY c.id LIMIT 1");$q->execute([$cut,time()-86400,$cut]);$id=$q->fetchColumn();if($id===false)break;
  $pending=false;foreach($tables as $table){if(microtime(true)>=$deadline){$pending=true;break;}$q=$d->prepare('DELETE FROM '.$table.' WHERE cycle_id=? LIMIT '.$limit);$q->execute([$id]);$deleted+=$q->rowCount();$q=$d->prepare('SELECT 1 FROM '.$table.' WHERE cycle_id=? LIMIT 1');$q->execute([$id]);if($q->fetchColumn()!==false){$pending=true;break;}}
  if(!$pending){$q=$d->prepare("DELETE FROM pipeline_cycles WHERE id=? AND state='done'");$q->execute([$id]);$cycles+=$q->rowCount();}
 }
 return ['deleted_rows'=>$deleted,'deleted_cycles'=>$cycles];
}
if(PHP_SAPI==='cli'&&realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){$lock=fopen(__DIR__.'/pipeline-cleanup.lock','c');if(!flock($lock,LOCK_EX|LOCK_NB)){echo "{\"state\":\"busy\"}\n";exit;}try{echo json_encode(pipeline_prune_completed(),JSON_THROW_ON_ERROR),PHP_EOL;}finally{flock($lock,LOCK_UN);fclose($lock);}}
