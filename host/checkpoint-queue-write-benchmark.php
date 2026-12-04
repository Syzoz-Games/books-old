<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/checkpoint-queue-integration.php';
$d=catalog_v2_db();if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
$requests=json_decode(file_get_contents(__DIR__.'/test-requests.json'),true,512,JSON_THROW_ON_ERROR);
if(isset($argv[2]))$requests=array_slice($requests,0,max(1,min(100,(int)$argv[2])));
$at=(int)($argv[1]??0);if($at<time()-3600||$at>time()+300)throw new LogicException('Supply recent fixed benchmark timestamp');
$d->beginTransaction();
try{
 $count=0;$before=(int)$d->query("SHOW SESSION STATUS LIKE 'Com_stmt_execute'")->fetch(PDO::FETCH_NUM)[1];$start=microtime(true);
 foreach($requests as $request){$records=$request['records'];foreach($records as &$r){$r['play']['checked_at']=$at;$r['play']['install_count']=456;$r['metadata']['title']='Updated benchmark';$r['metadata']['version_name']='3.0';}unset($r);
  v2_apply_update_envelope(['schema'=>1,'kind'=>'google_play','details_mode'=>'worker_patch','records'=>$records]);$count+=count($records);
 }
 $seconds=microtime(true)-$start;$queries=(int)$d->query("SHOW SESSION STATUS LIKE 'Com_stmt_execute'")->fetch(PDO::FETCH_NUM)[1]-$before;
 $tables=['games','game_details','game_metrics','game_commerce','game_categories','store_details','play_details','install_history_state','install_samples','growth_rates','catalog_index_state'];$hashes=[];
 foreach($tables as $t){$rows=$d->query('SELECT * FROM '.$t)->fetchAll();foreach($rows as &$row){unset($row['uploaded_at']);if($t==='catalog_index_state')unset($row['updated_at']);}unset($row);$rows=array_map('serialize',$rows);sort($rows,SORT_STRING);$hashes[$t]=hash('sha256',serialize($rows));}
 echo json_encode(['games'=>$count,'observation_timestamp'=>$at,'seconds'=>$seconds,'statement_executions'=>$queries,'table_hashes'=>$hashes,'rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
