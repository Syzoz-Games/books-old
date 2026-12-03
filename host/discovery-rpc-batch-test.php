<?php
declare(strict_types=1);require __DIR__.'/pipeline-protocol.php';$d=catalog_v2_db();
// Shadow only this connection's operational tables. The live cycle is untouched.
foreach(['pipeline_control','pipeline_cycles','pipeline_discovery_plans','pipeline_discovery_pages'] as $table){$row=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM);$sql=preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$row[1],1);$d->exec($sql);}
$d->exec('CREATE TEMPORARY TABLE games(id BIGINT,platform VARCHAR(16),package VARCHAR(250),KEY(package))');
$d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(1,'play',1)");$d->exec('INSERT INTO pipeline_control VALUES(1,1,0)');
$d->exec("INSERT INTO games VALUES(1,'mobile','com.example.a'),(2,'mobile','com.example.c'),(3,'windows','steam:570')");
pipeline_discovery_plan(1,'google_play',['snapshot'=>'2026-12-02_123456789','pages'=>100]);
function rpc_check(bool $condition,string $message):void{if(!$condition)throw new LogicException($message);}
function rpc_reject(Closure $fn):void{$rejected=false;try{$fn();}catch(InvalidArgumentException $e){$rejected=true;}rpc_check($rejected,'Invalid input was accepted');}
$packages=['com.example.a','com.example.b','com.example.c'];$hash=hash('sha256',implode("\n",$packages));
$reply=pipeline_discovery_page(1,'google_play',0,$hash,3,$packages);
rpc_check($reply===['processed'=>0,'total'=>3,'known_offset'=>0,'known'=>['com.example.a','com.example.c']],'Registration must return existing first-chunk identities');
$q=$d->query("SELECT packages FROM pipeline_discovery_pages WHERE cycle_id=1 AND provider='google_play' AND page_number=0");rpc_check($q->fetchColumn()===null,'Play package lists must not be duplicated in operational storage');
$d->exec("UPDATE pipeline_discovery_pages SET processed=2 WHERE cycle_id=1 AND provider='google_play' AND page_number=0");
$reply=pipeline_discovery_page(1,'google_play',0,$hash,3,$packages);rpc_check($reply['known_offset']===2&&$reply['known']===['com.example.c'],'Lookup must follow saved cursor');
$legacy=pipeline_discovery_page(1,'google_play',1,$hash,3);rpc_check($legacy===['processed'=>0,'total'=>3],'Legacy registration response changed');
$current=pipeline_request(['schema'=>2,'cycle'=>1,'provider'=>'google_play','action'=>'discovery-pages-current','pages'=>[0,1,99]]);
rpc_check($current===['pages'=>[['page'=>0,'processed'=>2,'total'=>3],['page'=>1,'processed'=>0,'total'=>3]]],'Batch lookup must omit unknown pages');
$single=pipeline_request(['schema'=>2,'cycle'=>1,'provider'=>'google_play','action'=>'discovery-page-current','page'=>0]);rpc_check($single===['page'=>['processed'=>2,'total'=>3]],'Existing singular route changed');
foreach([[],range(0,50),[0,0],[-1],[100000],['0']] as $bad)rpc_reject(fn()=>pipeline_discovery_pages_current(1,'google_play',$bad));
rpc_reject(fn()=>pipeline_discovery_page(1,'google_play',2,str_repeat('a',64),3,$packages));
rpc_reject(fn()=>pipeline_discovery_page(1,'google_play',2,$hash,2,$packages));
rpc_reject(fn()=>pipeline_discovery_page(1,'google_play',2,$hash,3,array_reverse($packages)));
rpc_reject(fn()=>pipeline_discovery_page(1,'google_play',2,$hash,3,['com.example.a','com.example.a','com.example.c']));
rpc_reject(fn()=>pipeline_discovery_page(1,'google_play',2,$hash,3,['com.example.a','invalid','com.example.c']));
$d->exec("UPDATE pipeline_cycles SET state='steam' WHERE id=1");pipeline_discovery_plan(1,'steam',['total'=>1,'page_size'=>100]);$steam=['steam:570'];
$reply=pipeline_discovery_page(1,'steam',0,hash('sha256','steam:570'),1,$steam);rpc_check($reply===['processed'=>0,'total'=>1,'packages'=>$steam],'Steam registration changed');
echo json_encode(['ok'=>true,'batched_read'=>true,'bounded_validation'=>true,'registration_known'=>true,'saved_cursor'=>true,'hash_validation'=>true,'old_clients_preserved'=>true,'no_play_package_storage'=>true,'temporary_tables_only'=>true]),PHP_EOL;
