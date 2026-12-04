<?php
declare(strict_types=1);
require __DIR__.'/pipeline-protocol.php';require_once __DIR__.'/pipeline-owners.php';
$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
function owner_page_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
// All writes, including generation and coordinator changes, use connection-local tables.
foreach(['games','game_metrics','game_details','install_history_state','install_samples','growth_rates','catalog_index_state','pipeline_control','pipeline_cycles','pipeline_owner_runs','pipeline_source_limits'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$ddl=preg_replace('/,\n\s*CONSTRAINT [^\n]+/','',$ddl);
 $d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
$d->exec("INSERT INTO pipeline_control(id,active_cycle,paused) VALUES(1,1,0)");
$d->prepare("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(1,'steam',?)")->execute([time()]);
$d->exec("INSERT INTO pipeline_source_limits(source) VALUES('steamspy_all')");
pipeline_owner_state(1);$permit=pipeline_owner_reserve(1,0);$at=$permit['checked_at'];$rows=[];
$game=$d->prepare("INSERT INTO games(id,package,platform,title) VALUES(?,?,'windows','Owner page fixture')");
$metric=$d->prepare('INSERT INTO game_metrics(game_id) VALUES(?)');
for($i=1;$i<=1000;$i++){
 $appid=3000000000+$i;$game->execute([$i,'steam:'.$appid]);$metric->execute([$i]);
 $rows[]=['appid'=>$appid,'installs'=>100,'installs_max'=>200,'installs_estimated'=>true,'installs_source'=>'steamspy','installs_checked_at'=>$at];
}
$payload=['page'=>0,'checked_at'=>$at,'source_rows'=>1000,'records'=>$rows,'invalid_appids'=>[]];
if(($argv[1]??'')==='before'){
 try{pipeline_owner_submit(1,$payload);throw new LogicException('Original size mismatch did not reproduce');}
 catch(InvalidArgumentException $e){owner_page_check($e->getMessage()==='Provide 1 to 500 games.','Unexpected failure: '.$e->getMessage());echo json_encode(['original_failure_reproduced'=>true,'source_rows'=>1000,'error'=>$e->getMessage()]),PHP_EOL;}
 exit;
}
// A bad second chunk must roll back the already valid first chunk and its cache generation.
$bad=$payload;$bad['records'][999]['installs']=-1;$rejected=false;
try{pipeline_owner_submit(1,$bad);}catch(InvalidArgumentException $e){$rejected=true;}
owner_page_check($rejected,'Invalid second chunk accepted');
owner_page_check((int)$d->query('SELECT COUNT(*) FROM game_metrics WHERE installs IS NOT NULL')->fetchColumn()===0,'First chunk escaped rollback');
owner_page_check((int)$d->query('SELECT COUNT(*) FROM install_samples')->fetchColumn()===0,'History escaped rollback');
owner_page_check((int)$d->query('SELECT COUNT(*) FROM catalog_index_state')->fetchColumn()===0,'Generation escaped rollback');
owner_page_check((int)$d->query('SELECT next_page FROM pipeline_owner_runs WHERE cycle_id=1')->fetchColumn()===0,'Failed page advanced cursor');
$result=pipeline_owner_submit(1,$payload);
owner_page_check($result['known_rows']===1000&&$result['next_page']===1&&$result['state']==='pending','Full page not acknowledged');
owner_page_check(count($result['result'])===2,'Expected two history-compatible chunks');
owner_page_check((int)$d->query('SELECT COUNT(*) FROM game_metrics WHERE installs=100')->fetchColumn()===1000,'Missing metrics');
owner_page_check((int)$d->query('SELECT COUNT(*) FROM install_samples WHERE total_installs=100')->fetchColumn()===1000,'Missing observations');
owner_page_check(pipeline_owner_submit(1,$payload)===$result,'Exact replay changed receipt');
owner_page_check((int)$d->query('SELECT COUNT(*) FROM install_samples')->fetchColumn()===1000,'Replay duplicated observations');
echo json_encode(['ok'=>true,'source_rows'=>1000,'history_chunks'=>2,'metrics_saved'=>1000,'observations_saved'=>1000,'second_chunk_rollback'=>true,'receipt_replay'=>true,'temporary_tables_only'=>true]),PHP_EOL;
