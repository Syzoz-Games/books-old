<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/bootstrap.php';
require __DIR__.'/transactions.php';
function crash_check(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
$d=catalog_v2_db();
crash_check($d->query('SELECT DATABASE()')->fetchColumn()==='syzondmr_capacity_test','Isolated database required');
$original=file_get_contents(__DIR__.'/pipeline-artifacts.php');
$start=strpos($original,'function pipeline_artifact_import(');
crash_check($start!==false,'Importer source missing');
$source=substr($original,$start);
$tables=['pipeline_artifact_slots','pipeline_control','pipeline_batches','pipeline_discovery_plans','pipeline_discovery_pages','pipeline_discovery_issues','pipeline_stages'];
foreach($tables as $name)$source=preg_replace('/\b'.preg_quote($name,'/').'\b/','verify_artifact_crash_'.$name,$source);
// Test-only pause immediately after the real transaction has returned. The
// before-commit pause is inside our synthetic catalog writer below.
$needle="   if(microtime(true)>=\$deadline)return";
crash_check(substr_count($source,$needle)===1,'Importer commit boundary changed');
$source=str_replace($needle,"   artifact_crash_pause('after');\n".$needle,$source);
eval($source);
function pipeline_require_active(int $cycle,string $provider):void{
 crash_check($cycle===1&&$provider==='google_play','Unexpected test identity');
}
function artifact_crash_pause(string $phase):void{
 if(($GLOBALS['crash_mode']??null)===$phase){file_put_contents($GLOBALS['crash_marker'],'ready');sleep(60);throw new RuntimeException('Parent failed to kill test child');}
}
function pipeline_request(array $request):array{
 $d=catalog_v2_db();
 $d->exec('UPDATE verify_artifact_crash_effects SET applications=applications+1 WHERE id=1');
 $d->exec("UPDATE verify_artifact_crash_pipeline_batches SET state='done' WHERE id=60");
 artifact_crash_pause('before');
 return ['state'=>'committed'];
}
if(($argv[1]??null)==='--child'){
 $GLOBALS['crash_mode']=$argv[2];$GLOBALS['crash_marker']=$argv[3];$file=$argv[4];
 pipeline_artifact_import(1,'google_play',0,str_repeat('a',64),hash_file('sha256',$file),$file,1);exit;
}
$schemas=[
 'pipeline_control'=>'id INT PRIMARY KEY',
 'pipeline_artifact_slots'=>"cycle_id BIGINT,provider VARCHAR(16),slot INT,input_hash CHAR(64),result_hash CHAR(64) NULL,applied_seq BIGINT DEFAULT 0,applied_offset BIGINT DEFAULT 0,state VARCHAR(16) DEFAULT 'pending',updated_at BIGINT DEFAULT 0,PRIMARY KEY(cycle_id,provider,slot)",
 'pipeline_batches'=>'id BIGINT PRIMARY KEY,cycle_id BIGINT,provider VARCHAR(16),state VARCHAR(16)',
 'pipeline_discovery_plans'=>'cycle_id BIGINT,provider VARCHAR(16),page_count INT',
 'pipeline_discovery_pages'=>'cycle_id BIGINT,provider VARCHAR(16),page_number INT,processed INT,total_items INT',
 'pipeline_discovery_issues'=>'provider VARCHAR(16),retry_slot INT,last_cycle BIGINT',
 'pipeline_stages'=>'cycle_id BIGINT,provider VARCHAR(16),rankings_done INT',
 'effects'=>'id INT PRIMARY KEY,applications INT'
];
$created=[];$child=null;$pipes=[];
$root=sys_get_temp_dir().'/artifact-crash-'.bin2hex(random_bytes(8));mkdir($root,0700);
$file=$root.'/commands.jsonl';$marker=$root.'/ready';
file_put_contents($file,json_encode(['seq'=>1,'request'=>['schema'=>2,'cycle'=>1,'provider'=>'google_play','action'=>'submit','batch'=>60,'lease_token'=>str_repeat('b',64),'records'=>[]]],JSON_THROW_ON_ERROR)."\n");
try{
 foreach($schemas as $name=>$columns){$table='verify_artifact_crash_'.$name;$d->exec('CREATE TABLE '.$table.'('.$columns.') ENGINE=InnoDB');$created[]=$table;}
 $d->exec('INSERT INTO verify_artifact_crash_pipeline_control VALUES(1)');
 $d->exec("INSERT INTO verify_artifact_crash_pipeline_discovery_plans VALUES(1,'google_play',0)");
 $d->exec("INSERT INTO verify_artifact_crash_pipeline_batches VALUES(60,1,'google_play','leased')");
 $d->exec('INSERT INTO verify_artifact_crash_effects VALUES(1,0)');
 $d->prepare('INSERT INTO verify_artifact_crash_pipeline_artifact_slots(cycle_id,provider,slot,input_hash) VALUES(1,?,0,?)')->execute(['google_play',str_repeat('a',64)]);
 foreach(['before','after'] as $mode){
  $d->exec('UPDATE verify_artifact_crash_effects SET applications=0');
  $d->exec("UPDATE verify_artifact_crash_pipeline_batches SET state='leased'");
  $d->exec("UPDATE verify_artifact_crash_pipeline_artifact_slots SET state='pending',result_hash=NULL,applied_seq=0,applied_offset=0");
  if(is_file($marker))unlink($marker);
  $child=proc_open([PHP_BINARY,__FILE__,'--child',$mode,$marker,$file],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
  crash_check(is_resource($child),'Could not start crash fixture');fclose($pipes[0]);unset($pipes[0]);
  $until=microtime(true)+15;
  while(!is_file($marker)&&microtime(true)<$until){usleep(50000);clearstatcache(true,$marker);if(!proc_get_status($child)['running'])break;}
  crash_check(is_file($marker),'Child did not reach crash boundary');
  proc_terminate($child,9);foreach($pipes as $pipe)fclose($pipe);$pipes=[];proc_close($child);$child=null;
  $expected=$mode==='before'?0:1;
  crash_check((int)$d->query('SELECT applications FROM verify_artifact_crash_effects')->fetchColumn()===$expected,'Catalog effects crossed transaction boundary');
  crash_check((int)$d->query('SELECT applied_seq FROM verify_artifact_crash_pipeline_artifact_slots')->fetchColumn()===$expected,'Cursor crossed transaction boundary');
  $result=pipeline_artifact_import(1,'google_play',0,str_repeat('a',64),hash_file('sha256',$file),$file,1);
  crash_check($result['state']==='done','Interrupted import did not recover');
  pipeline_artifact_import(1,'google_play',0,str_repeat('a',64),hash_file('sha256',$file),$file,1);
  crash_check((int)$d->query('SELECT applications FROM verify_artifact_crash_effects')->fetchColumn()===1,'Recovery duplicated or lost an application');
 }
 echo json_encode(['ok'=>true,'killed_before_commit'=>true,'killed_after_commit'=>true,'resume_exactly_once'=>true,'importer_source_sha256'=>hash('sha256',$original),'scope'=>'Real importer and transaction helper on isolated tables with synthetic catalog write']),PHP_EOL;
}finally{
 if(is_resource($child)){proc_terminate($child,9);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($child);}
 foreach(array_reverse($created) as $table)$d->exec('DROP TABLE '.$table);
 foreach(glob($root.'/*') as $path)unlink($path);rmdir($root);
}
