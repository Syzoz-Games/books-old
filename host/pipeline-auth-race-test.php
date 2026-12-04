<?php
declare(strict_types=1);
/** Two-connection final-fence proof; only isolated verify_concurrency_fence_* rows are written. */
function fence_source(string $source):string {
 $source=preg_replace('/require_once __DIR__\.\x27\/[^\x27]+\x27;/', '',$source);
 foreach(['pipeline_control','pipeline_cycles','pipeline_stages','pipeline_batches','pipeline_runs','games','game_market_ratings'] as $table)$source=preg_replace('/\b(FROM|JOIN|UPDATE|INTO) '.preg_quote($table,'/').'\b/i','$1 verify_concurrency_fence_'.$table,$source);
 preg_match_all('/\b(?:FROM|JOIN|INTO)\s+([a-z_][a-z_0-9]*)|\bUPDATE\s+([a-z_][a-z_0-9]*)\s+SET\b/i',$source,$refs,PREG_SET_ORDER);
 foreach($refs as $ref){$table=$ref[1]?:$ref[2];if(!str_starts_with($table,'verify_concurrency_fence_'))throw new LogicException('Unmapped SQL table: '.$table);}
 if(str_contains($source,'require_once'))throw new LogicException('Unexpected include');return str_starts_with($source,'<?php')?substr($source,5):$source;
}
$runOriginal=file_get_contents(__DIR__.'/pipeline-runs.php');eval(fence_source($runOriginal));eval(fence_source(file_get_contents(__DIR__.'/pipeline-claims.php')));
$discovery=file_get_contents(__DIR__.'/pipeline-discovery.php');$begin=strpos($discovery,'function pipeline_require_active(');$end=strpos($discovery,"\nfunction ",$begin+1);if($begin===false||$end===false)throw new LogicException('Active-stage source missing');eval(fence_source(substr($discovery,$begin,$end-$begin)));
function pipeline_request(array $request):array {
 if($request['action']==='claim')return pipeline_claim(1,'steam',1);
 if(!in_array($request['action'],['rotate-race','pause-race'],true))throw new InvalidArgumentException('Unexpected fixture action');
 $process=proc_open([PHP_BINARY,__FILE__,$request['action']==='rotate-race'?'--rotate':'--pause'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Cannot start competing connection');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($process);if($status!==0||trim($out)!=='committed')throw new RuntimeException('Competing transaction failed: '.$err);
 catalog_v2_db()->exec('INSERT INTO verify_concurrency_fence_effects(id) VALUES(1)');return ['fixture_write'=>true];
}
if(($argv[1]??'')==='--check-source'){echo json_encode(['ok'=>true,'source_compiles'=>true,'production_sql_references'=>0]),PHP_EOL;exit;}
require __DIR__.'/bootstrap.php';require __DIR__.'/transactions.php';$d=catalog_v2_db();$d->exec('SET SESSION innodb_lock_wait_timeout=3, max_statement_time=3');
if(($argv[1]??'')==='--rotate'){pipeline_register_dispatch(1,'steam',str_repeat('a',40),str_repeat('b',64));echo "committed\n";exit;}
if(($argv[1]??'')==='--pause'){$d->exec('UPDATE verify_concurrency_fence_pipeline_control SET paused=1 WHERE id=1');echo "committed\n";exit;}
function fence_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$tables=['pipeline_cycles','pipeline_control','pipeline_stages','pipeline_batches','pipeline_runs','games','effects'];$created=[];
try{
 foreach($tables as $name){$q=$d->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute(['verify_concurrency_fence_'.$name]);fence_check((int)$q->fetchColumn()===0,'Fixture table already exists');}
 $schema=file_get_contents(__DIR__.'/pipeline-schema.sql').file_get_contents(__DIR__.'/pipeline-runs-schema.sql');foreach(array_slice($tables,0,5) as $name){if(!preg_match('/CREATE TABLE IF NOT EXISTS '.preg_quote($name,'/').' \([\s\S]+?\) ENGINE=InnoDB;/', $schema,$match))throw new LogicException('Schema missing');$d->exec(str_replace('CREATE TABLE IF NOT EXISTS '.$name,'CREATE TABLE verify_concurrency_fence_'.$name,$match[0]));$created[]='verify_concurrency_fence_'.$name;}
 $d->exec('CREATE TABLE verify_concurrency_fence_games(id INT PRIMARY KEY,package VARCHAR(250),platform VARCHAR(16),availability VARCHAR(16)) ENGINE=InnoDB');$created[]='verify_concurrency_fence_games';$d->exec('CREATE TABLE verify_concurrency_fence_effects(id INT PRIMARY KEY) ENGINE=InnoDB');$created[]='verify_concurrency_fence_effects';
 $d->exec("INSERT INTO verify_concurrency_fence_pipeline_control(id,active_cycle,paused) VALUES(1,1,0)");$d->exec("INSERT INTO verify_concurrency_fence_pipeline_cycles(id,state,created_at) VALUES(1,'steam',UNIX_TIMESTAMP())");$d->exec("INSERT INTO verify_concurrency_fence_pipeline_stages(cycle_id,provider,max_game_id) VALUES(1,'steam',1)");$d->exec("INSERT INTO verify_concurrency_fence_games VALUES(1,'steam:1','windows','live')");
 $ticket=str_repeat('a',64);pipeline_register_dispatch(1,'steam',str_repeat('a',40),$ticket);$request=['schema'=>2,'cycle'=>1,'provider'=>'steam','dispatch_token'=>$ticket,'github'=>['run_id'=>'1','attempt'=>1,'sha'=>str_repeat('a',40)]];pipeline_bind_run($request);
 $t=microtime(true);$rejected=false;try{pipeline_authenticated_request($request+['action'=>'rotate-race']);}catch(InvalidArgumentException $e){$rejected=true;}$rotationMs=round((microtime(true)-$t)*1000,2);fence_check($rejected,'Stale ticket committed after rotation');fence_check((int)$d->query('SELECT COUNT(*) FROM verify_concurrency_fence_effects')->fetchColumn()===0,'Rotated request escaped rollback');
 $request['dispatch_token']=str_repeat('b',64);$request['github']['run_id']='2';pipeline_bind_run($request);$rejected=false;try{pipeline_authenticated_request($request+['action'=>'pause-race']);}catch(InvalidArgumentException $e){$rejected=true;}fence_check($rejected,'Paused request committed');fence_check((int)$d->query('SELECT COUNT(*) FROM verify_concurrency_fence_effects')->fetchColumn()===0,'Paused request escaped rollback');
 $d->exec('UPDATE verify_concurrency_fence_pipeline_control SET paused=0 WHERE id=1');$claim=pipeline_authenticated_request($request+['action'=>'claim']);fence_check($claim['state']==='claimed'&&count($claim['games'])===1,'Normal claim failed final fence');fence_check((int)$d->query('SELECT COUNT(*) FROM verify_concurrency_fence_pipeline_batches')->fetchColumn()===1,'Authorized claim not committed');
 echo json_encode(['ok'=>true,'run_source_sha256'=>hash('sha256',$runOriginal),'two_connections'=>true,'rotation_after_preauth_rolled_back'=>true,'pause_after_preauth_rolled_back'=>true,'normal_claim_committed'=>true,'rotation_ms'=>$rotationMs,'scope'=>'Actual auth/register/claim functions against isolated tables only.']),PHP_EOL;
}finally{if($d->inTransaction())$d->rollBack();foreach(array_reverse($created) as $name)$d->exec('DROP TABLE '.$name);}
