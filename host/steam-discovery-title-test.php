<?php
declare(strict_types=1);require __DIR__.'/pipeline-protocol.php';
$d=catalog_v2_db();if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
function title_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function title_reject(Closure $f):void{try{$f();}catch(InvalidArgumentException $e){return;}throw new LogicException('Expected rejection');}
foreach(['pipeline_control','pipeline_cycles','pipeline_stages','pipeline_discovery_plans','pipeline_discovery_pages','pipeline_discovery_issues','pipeline_discovery_retry_receipts','pipeline_owner_runs'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$ddl=preg_replace('/,\n\s*CONSTRAINT [^\n]+/','',$ddl);$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
$d->beginTransaction();
try{
 $appid=random_int(4200000000,4290000000);$p='steam:'.$appid;$slot=crc32($p)%60;$at=time();
 $alias=($argv[1]??'')==='--alias';$platform=($argv[1]??'')==='--platform';$issueCode=$platform?'steam_platform_unavailable':'steam_title_unavailable';$missing=$platform?['windows'=>null]:['title'=>''];if($alias){$issueCode='steam_identity_alias';$missing=['canonical_appid'=>34330,'store_url_path'=>'app/34330/Verified_alias'];}
 $d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(1,'steam',1),(2,'steam',1),(3,'steam',1),(4,'steam',1)");$d->exec('INSERT INTO pipeline_control VALUES(1,1,0)');
 $d->exec("INSERT INTO pipeline_stages(cycle_id,provider,max_game_id,scan_done,discovery_done,rankings_done) VALUES(1,'steam',0,1,0,1),(2,'steam',0,1,1,1),(3,'steam',0,1,1,1),(4,'steam',0,1,1,1)");
 $d->exec("INSERT INTO pipeline_owner_runs(cycle_id,state) VALUES(1,'done'),(2,'done'),(3,'done'),(4,'done')");
 pipeline_discovery_plan(1,'steam',['total'=>1,'page_size'=>100]);pipeline_discovery_page(1,'steam',0,hash('sha256',$p),1,[$p]);
 $e=[$p=>['evidence'=>$issueCode,'success'=>1,'appid'=>$appid]+$missing];
 if($alias){
  $audit=['source_total'=>2,'source_app_rows'=>2,'entries'=>[['package'=>'steam:34330','position'=>2]],'excluded'=>[['package'=>$p,'position'=>1]+$e[$p]]];
  pipeline_validate_ranking_audit($audit);
  $bad=$audit;$bad['excluded'][0]['store_url_path']='app/999/Wrong';title_reject(fn()=>pipeline_validate_ranking_audit($bad));
 }
 title_reject(fn()=>pipeline_steam_discovery_submit(1,0,0,[$p],[],[],[$p=>['evidence'=>$issueCode,'success'=>1,'appid'=>$appid]+($alias?['canonical_appid'=>34330,'store_url_path'=>'app/999/Wrong_identity']:($platform?['windows'=>false]:['title'=>'Actual title']))],$at));
 $receipt=pipeline_steam_discovery_submit(1,0,0,[$p],[],[],$e,$at);
 title_check($receipt['processed']===1&&$receipt['result']['deferred_discovery_observations']===1,'Empty title stalled or lost');
 title_check(pipeline_steam_discovery_submit(1,0,0,[$p],[],[],$e,$at)===$receipt,'Replay differs');
 title_check((int)$d->query('SELECT attempts FROM pipeline_discovery_issues')->fetchColumn()===1,'Replay counted twice');
 $game=$d->prepare('SELECT * FROM games WHERE package=?');$game->execute([$p]);title_check($game->fetch()===false,'Nameless game created');
 title_check(pipeline_discovery_retry_current(1,$slot,'steam')['packages']===[],'Same-cycle retry loop');
 $d->exec('UPDATE pipeline_control SET active_cycle=2');title_check(!pipeline_stage_status(2,'steam')['ready'],'Due retries ignored');
 title_check(pipeline_discovery_retry_current(2,$slot,'steam')['packages']===[$p],'Retry identity lost');
 title_reject(fn()=>pipeline_steam_discovery_retry_submit(2,($slot+1)%60,[$p],[],[],$e,$at));
 $again=pipeline_steam_discovery_retry_submit(2,$slot,[$p],[],[],$e,$at);
 title_check(pipeline_steam_discovery_retry_submit(2,$slot,[$p],[],[],$e,$at)===$again,'Retry receipt differs');
 title_check(pipeline_stage_status(2,'steam')['ready'],'Recorded retry did not complete');
 $d->exec('UPDATE pipeline_control SET active_cycle=3');
 $rows=[['appid'=>$appid,'name'=>'Recovered title fixture','type'=>'game','windows'=>true]];$details=[['schema'=>1,'appid'=>$appid,'checked_at'=>$at]];
 $recovered=pipeline_steam_discovery_retry_submit(3,$slot,[$p],$rows,$details,[],$at);
 title_check(pipeline_steam_discovery_retry_submit(3,$slot,[$p],$rows,$details,[],$at)===$recovered,'Resolved replay lost');
 $game->execute([$p]);$before=$game->fetch();title_check($before['title']==='Recovered title fixture','Recovered title not imported');
 title_check((int)$d->query('SELECT COUNT(*) FROM pipeline_discovery_issues')->fetchColumn()===0,'Resolved issue not cleared');
 pipeline_save_discovery_outcomes($d,3,[],[$p=>['code'=>$issueCode,'checked_at'=>$at]],'steam');$d->exec('UPDATE pipeline_control SET active_cycle=4');
 pipeline_steam_discovery_retry_submit(4,$slot,[$p],[],[],$e,$at);$game->execute([$p]);title_check($game->fetch()===$before,'Blank observation changed saved game');
 pipeline_validate_outcomes('steam',[$p],[],[$p=>['code'=>$issueCode,'source_result'=>1,'checked_at'=>$at]+$missing]);
 echo json_encode(['ok'=>true,'issue'=>$issueCode,'unknown_not_imported'=>true,'page_and_issue_atomic'=>true,'exact_replay'=>true,'later_cycle_retry_without_source_page'=>true,'recovered_listing_imported'=>true,'saved_game_preserved'=>true,'all_writes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
