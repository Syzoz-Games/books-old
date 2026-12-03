<?php
declare(strict_types=1);
/** Isolated integration harness. It never rewrites or executes production control/game tables. */
function isolated_claim_source(string $source):string {
 $source=preg_replace('/require_once __DIR__\.\x27\/(?:bootstrap|transactions)\.php\x27;/', '', $source);
 foreach(['pipeline_control','pipeline_cycles','pipeline_stages','pipeline_batches','games'] as $table){
  $source=preg_replace('/\b(FROM|JOIN|UPDATE|INTO) '.preg_quote($table,'/').'\b/i', '$1 verify_concurrency_'.$table,$source);
  if(preg_match('/\b(?:FROM|JOIN|UPDATE|INTO) '.preg_quote($table,'/').'\b/i',$source))throw new LogicException('Production SQL reference remained');
 }
 preg_match_all('/\b(?:FROM|JOIN|UPDATE|INTO)\s+([a-z_][a-z_0-9]*)/i',$source,$references);
 foreach($references[1] as $table)if(!str_starts_with($table,'verify_concurrency_'))throw new LogicException('Unmapped SQL table reference: '.$table);
 if(str_contains($source,'require_once'))throw new LogicException('Unexpected source include');
 return substr($source,5);
}
$claimOriginal=file_get_contents(__DIR__.'/pipeline-claims.php');$source=isolated_claim_source($claimOriginal);
$mobile=file_get_contents(__DIR__.'/mobile-write.php');$begin=strpos($mobile,'function v2_resolve_facet_ids(');$end=strpos($mobile,"\nfunction v2_save_play(",$begin);
if($begin===false||$end===false)throw new LogicException('Facet helper unavailable');
$facetSource=substr($mobile,$begin,$end-$begin);$facetSource=str_replace(['FROM facets ','INTO facets('],['FROM verify_concurrency_facets ','INTO verify_concurrency_facets('],$facetSource);eval($facetSource);

if(($argv[1]??'')==='--check-source'){
 eval($source);
 if(!function_exists('pipeline_claim')||!function_exists('pipeline_commit_claim'))throw new LogicException('Claim functions missing');
 echo json_encode(['ok'=>true,'source_compiles'=>true,'production_sql_references'=>0]),PHP_EOL;exit;
}
require __DIR__.'/bootstrap.php';require __DIR__.'/transactions.php';eval($source);
function concurrency_check(bool $ok,string $why):void {if(!$ok)throw new LogicException($why);}
function commit_fixture(array $claim):array {
 return pipeline_commit_claim(1,'steam',$claim['batch'],$claim['lease_token'],['identity'=>$claim['batch']],function(array $payload,array $ids){
  $d=catalog_v2_db();$labels=array_merge(array_map(fn($i)=>'common'.$i,range(0,19)),array_map(fn($i)=>'new'.$i,range(0,4)));if($payload['identity']%2)$labels=array_reverse($labels);$resolved=v2_resolve_facet_ids($d,'engine',$labels);concurrency_check(count($resolved)===25&&count(array_unique($resolved))===25,'Facet resolution mismatch');$marks=implode(',',array_fill(0,count($ids),'(?)'));$d->prepare('INSERT INTO verify_concurrency_effects(game_id) VALUES '.$marks)->execute($ids);return ['applied'=>count($ids)];
 });
}
$d=catalog_v2_db();$d->exec('SET SESSION innodb_lock_wait_timeout=5, max_statement_time=5');
if(($argv[1]??'')==='--worker'){
 $slot=(int)($argv[2]??-1);if($slot<0||$slot>7)throw new InvalidArgumentException('Invalid worker');$latencies=[];$batches=[];
 for($logical=$slot;$logical<60;$logical+=8)for($n=0;$n<2;$n++){
  $t=microtime(true);$claim=pipeline_claim(1,'steam',50);concurrency_check($claim['state']==='claimed','Expected claim');$receipt=commit_fixture($claim);concurrency_check(commit_fixture($claim)===$receipt,'Replay changed receipt');$latencies[]=round((microtime(true)-$t)*1000,3);$batches[]=$claim['batch'];
 }
 echo json_encode(['logical_workers'=>count(range($slot,59,8)),'batches'=>$batches,'latencies_ms'=>$latencies,'peak_memory_bytes'=>memory_get_peak_usage(true)]),PHP_EOL;exit;
}
$names=['verify_concurrency_pipeline_control','verify_concurrency_pipeline_cycles','verify_concurrency_pipeline_stages','verify_concurrency_pipeline_batches','verify_concurrency_games','verify_concurrency_effects','verify_concurrency_facets'];$created=[];$children=[];
try{
 foreach($names as $name){$q=$d->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$name]);concurrency_check((int)$q->fetchColumn()===0,'Isolated table already exists: '.$name);}
 $schema=file_get_contents(__DIR__.'/pipeline-schema.sql');
 foreach(['pipeline_cycles','pipeline_control','pipeline_stages','pipeline_batches'] as $table){
  if(!preg_match('/CREATE TABLE IF NOT EXISTS '.preg_quote($table,'/').' \([\s\S]+?\) ENGINE=InnoDB;/', $schema,$match))throw new LogicException('Missing schema');
  $sql=str_replace('CREATE TABLE IF NOT EXISTS '.$table,'CREATE TABLE verify_concurrency_'.$table,$match[0]);$d->exec($sql);$created[]='verify_concurrency_'.$table;
 }
 $d->exec("CREATE TABLE verify_concurrency_games(id BIGINT UNSIGNED PRIMARY KEY,package VARCHAR(250) NOT NULL,platform VARCHAR(16) NOT NULL,availability VARCHAR(16) NOT NULL,KEY platform_cursor(platform,id)) ENGINE=InnoDB");$created[]='verify_concurrency_games';
 $d->exec('CREATE TABLE verify_concurrency_effects(game_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');$created[]='verify_concurrency_effects';
 $d->exec("CREATE TABLE verify_concurrency_facets(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,kind VARCHAR(32) NOT NULL,label VARCHAR(80) NOT NULL,UNIQUE KEY identity_key(kind,label)) ENGINE=InnoDB");$created[]='verify_concurrency_facets';
 $insert=$d->prepare('INSERT INTO verify_concurrency_facets(kind,label) VALUES(?,?)');for($i=0;$i<20;$i++)$insert->execute(['engine','common'.$i]);
 $d->exec("INSERT INTO verify_concurrency_pipeline_control(id,active_cycle,paused) VALUES(1,1,0)");$d->exec("INSERT INTO verify_concurrency_pipeline_cycles(id,state,created_at) VALUES(1,'steam',UNIX_TIMESTAMP())");$d->exec("INSERT INTO verify_concurrency_pipeline_stages(cycle_id,provider,max_game_id) VALUES(1,'steam',6000)");
 for($start=1;$start<=6000;$start+=250){$values=[];$args=[];for($i=$start;$i<$start+250;$i++){$values[]='(?,?,?,?)';array_push($args,$i,'steam:'.$i,'windows','live');}$d->prepare('INSERT INTO verify_concurrency_games(id,package,platform,availability) VALUES'.implode(',',$values))->execute($args);}
 $before=['active_cycle'=>$d->query('SELECT active_cycle FROM pipeline_control WHERE id=1')->fetchColumn(),'games'=>$d->query('SELECT MAX(id) FROM games')->fetchColumn()];
 $start=microtime(true);
 for($slot=0;$slot<8;$slot++){$process=proc_open([PHP_BINARY,__FILE__,'--worker',(string)$slot],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);concurrency_check(is_resource($process),'Could not start child');fclose($pipes[0]);$children[]=[$process,$pipes];}
 $ids=[];$latencies=[];$peakMemory=0;
 foreach($children as [$process,$pipes]){$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);concurrency_check($exit===0,'Worker failed: '.$stderr);$r=json_decode($stdout,true,512,JSON_THROW_ON_ERROR);$ids=array_merge($ids,$r['batches']);$latencies=array_merge($latencies,$r['latencies_ms']);$peakMemory=max($peakMemory,$r['peak_memory_bytes']);}$children=[];
 $elapsed=microtime(true)-$start;concurrency_check((int)$d->query('SELECT COUNT(*) FROM verify_concurrency_facets')->fetchColumn()===25,'Concurrent facet dictionary duplicated labels');concurrency_check(count($ids)===120&&count(array_unique($ids))===120,'Claims overlap');concurrency_check((int)$d->query('SELECT COUNT(*) FROM verify_concurrency_effects')->fetchColumn()===6000,'Missing or duplicate effects');concurrency_check(pipeline_claim(1,'steam',50)['state']==='drained','Snapshot not drained');
 // Reclaim an expired lease, reject its original token, then verify rollback and replay.
 $d->exec("UPDATE verify_concurrency_pipeline_stages SET cursor_id=0,scan_done=0,max_game_id=1 WHERE cycle_id=1");$old=pipeline_claim(1,'steam',1);$d->prepare('UPDATE verify_concurrency_pipeline_batches SET lease_until=0 WHERE id=?')->execute([$old['batch']]);$fresh=pipeline_claim(1,'steam',1);concurrency_check($fresh['batch']===$old['batch']&&$fresh['lease_token']!==$old['lease_token'],'Expired lease not fenced');
 $rejected=false;try{pipeline_commit_claim(1,'steam',$old['batch'],$old['lease_token'],[],fn()=>['ok'=>true]);}catch(RuntimeException $e){$rejected=true;}concurrency_check($rejected,'Stale token accepted');
 $failed=false;try{pipeline_commit_claim(1,'steam',$fresh['batch'],$fresh['lease_token'],[],function()use($d){$d->exec('DELETE FROM verify_concurrency_effects WHERE game_id=1');throw new RuntimeException('Injected write failure');});}catch(RuntimeException $e){$failed=true;}concurrency_check($failed&&(int)$d->query('SELECT COUNT(*) FROM verify_concurrency_effects WHERE game_id=1')->fetchColumn()===1,'Partial effect escaped rollback');
 $receipt=pipeline_commit_claim(1,'steam',$fresh['batch'],$fresh['lease_token'],[],fn()=>['ok'=>true]);concurrency_check($receipt===['ok'=>true],'Reclaimed commit failed');
 $after=['active_cycle'=>$d->query('SELECT active_cycle FROM pipeline_control WHERE id=1')->fetchColumn(),'games'=>$d->query('SELECT MAX(id) FROM games')->fetchColumn()];concurrency_check($before===$after,'Production control/game boundary changed during fixture');sort($latencies);$count=count($latencies);
 $plans=['snapshot'=>$d->query("EXPLAIN SELECT id FROM games WHERE platform='windows' AND id>100000 AND id<=1500000 ORDER BY id LIMIT 50")->fetchAll(),'leases'=>$d->query("EXPLAIN SELECT id,game_ids FROM pipeline_batches WHERE cycle_id=1 AND provider='steam' AND state='leased' AND lease_until<=UNIX_TIMESTAMP() ORDER BY lease_until,id LIMIT 1 FOR UPDATE")->fetchAll()];
 echo json_encode(['ok'=>true,'claim_source_sha256'=>hash('sha256',$claimOriginal),'concurrent_shared_facets'=>true,'logical_workers'=>60,'concurrent_connections'=>8,'batches'=>120,'games'=>6000,'seconds'=>round($elapsed,3),'max_worker_peak_bytes'=>$peakMemory,'batch_plus_replay_ms'=>['median'=>$latencies[intdiv($count,2)],'p95'=>$latencies[(int)floor(($count-1)*.95)],'max'=>max($latencies)],'lease_fencing'=>true,'write_rollback'=>true,'production_boundary_unchanged'=>true,'query_plans'=>$plans,'scope'=>'Actual claim/receipt code on isolated tables; does not measure full canonical writer or 60 simultaneous DB sessions.']),PHP_EOL;
}finally{
 foreach($children as [$process,$pipes]){if(is_resource($process))proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process))proc_close($process);}
 foreach(array_reverse($created) as $name)$d->exec('DROP TABLE '.$name);
}
