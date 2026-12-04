<?php
declare(strict_types=1);
require __DIR__.'/pipeline-protocol.php';require __DIR__.'/checkpoint-batch.php';
$d=catalog_v2_db();
// Every mutable table used below is connection-local. No production writes.
foreach(['pipeline_control','pipeline_cycles','pipeline_runs','pipeline_discovery_plans','pipeline_discovery_pages','pipeline_discovery_issues','pipeline_discovery_retry_receipts'] as $table){$ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));}
$d->exec('CREATE TEMPORARY TABLE games(id BIGINT,platform VARCHAR(16),package VARCHAR(250),KEY(package))');
$d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(1,'play',1)");$d->exec('INSERT INTO pipeline_control VALUES(1,1,0)');
$sha=str_repeat('a',40);$ticket=pipeline_register_dispatch(1,'google_play',$sha,str_repeat('b',64));
$base=['schema'=>2,'cycle'=>1,'provider'=>'google_play'];$identity=['github'=>['run_id'=>'99','sha'=>$sha,'attempt'=>1],'dispatch_token'=>$ticket];
pipeline_bind_run($base+$identity+['action'=>'bind-run']);pipeline_discovery_plan(1,'google_play',['snapshot'=>'2026-12-04_123456789','pages'=>100]);
function batch_check(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
function run_test_batch(array $requests):array{global $base,$identity;$outer=$base+$identity+['action'=>'checkpoint-batch','requests'=>$requests];$items=checkpoint_batch_requests($outer);pipeline_authorize_run($outer,false);return checkpoint_run_batch($items,fn($r)=>pipeline_authenticated_request($r));}
$register=[];$submit=[];
for($i=0;$i<100;$i++){$p='com.example.batch'.$i;$register[]=$base+['action'=>'discovery-page','page'=>$i,'content_hash'=>hash('sha256',$p),'total'=>1,'packages'=>[$p]];if($i<10)$submit[]=$base+['action'=>'discovery-submit','page'=>$i,'offset'=>0,'packages'=>[$p],'records'=>[],'excluded'=>[$p=>['availability'=>'excluded','evidence'=>'play_rpc_not_found']]];}
$registration=run_test_batch($register);batch_check(count(array_filter($registration['results'],fn($r)=>$r['status']==='ok'))===100,'Registration batch incomplete');
$bad=$submit;$bad[5]['offset']=99;$partial=run_test_batch($bad);
batch_check($partial['results'][5]['status']==='rejected','Invalid member was accepted');
batch_check((int)$d->query('SELECT SUM(processed) FROM pipeline_discovery_pages')->fetchColumn()===9,'Valid neighbors failed or invalid page advanced');
$complete=run_test_batch($submit);$replay=run_test_batch($submit);
batch_check($complete===$replay,'Receipt replay changed');batch_check((int)$d->query('SELECT SUM(processed) FROM pipeline_discovery_pages')->fetchColumn()===10,'Replay double-counted pages');
$wrong=$base+['action'=>'checkpoint-batch','requests'=>[$register[10]],'github'=>$identity['github'],'dispatch_token'=>str_repeat('c',64)];$rejected=false;
try{pipeline_authorize_run($wrong,false);}catch(InvalidArgumentException $e){$rejected=true;}batch_check($rejected,'Stale identity accepted');
$d->exec('UPDATE pipeline_control SET paused=1 WHERE id=1');$paused=checkpoint_run_batch(checkpoint_batch_requests($base+$identity+['action'=>'checkpoint-batch','requests'=>[$submit[0]]]),fn($r)=>pipeline_authenticated_request($r));
batch_check($paused['results'][0]['status']!=='ok','Paused batch accepted');
echo json_encode(['ok'=>true,'temporary_tables_only'=>true,'registrations'=>100,'independent_page_transactions'=>true,'replay_idempotent'=>true,'pause_enforced'=>true,'identity_enforced'=>true,'production_catalog_writes'=>0]),PHP_EOL;
