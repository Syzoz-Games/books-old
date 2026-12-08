<?php
declare(strict_types=1);
require __DIR__.'/pipeline-protocol.php';
$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
function race_check(bool $ok,string $why):void {if(!$ok)throw new LogicException($why);}
foreach(['pipeline_control','pipeline_cycles','pipeline_discovery_issues','pipeline_discovery_retry_receipts'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];
 $ddl=preg_replace('/,\n\s*CONSTRAINT [^\n]+/','',$ddl);
 $d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
$d->beginTransaction();
try{
 $at=time();$cycle=48;
 $d->exec("INSERT INTO pipeline_control VALUES(1,48,0)");
 $d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(48,'steam',1)");
 foreach(['steam','google_play'] as $provider){
  $d->exec("UPDATE pipeline_cycles SET state='".($provider==='steam'?'steam':'play')."'");
  $packages=[];$slot=11;
  for($i=4200000000;count($packages)<2;$i++){
   $p=$provider==='steam'?'steam:'.$i:'com.retry.race'.$i;
   if(crc32($p)%60===$slot)$packages[]=$p;
  }
  sort($packages,SORT_STRING);[$first,$second]=$packages;
  $issue=fn($p)=>['code'=>$provider==='steam'?'steam_title_unavailable':'play_category_unavailable','checked_at'=>$at];
  $deferred=[];foreach($packages as $p)$deferred[$p]=$issue($p);
  $submit=function(array $ids,int $useSlot=11)use($provider,$cycle,$at){
   if($provider==='steam'){
    $excluded=[];foreach($ids as $p)$excluded[$p]=['evidence'=>'steam_title_unavailable','success'=>1,'appid'=>(int)substr($p,6),'title'=>''];
    return pipeline_steam_discovery_retry_submit($cycle,$useSlot,$ids,[],[],$excluded,$at);
   }
   $deferred=[];foreach($ids as $p)$deferred[$p]=['code'=>'play_category_unavailable','checked_at'=>$at];
   return pipeline_discovery_retry_submit($cycle,$useSlot,$ids,[],[],$deferred);
  };
  // Retry worker reads two IDs; a normal discovery worker resolves one before submission.
  pipeline_save_discovery_outcomes($d,47,[],$deferred,$provider);
  race_check(pipeline_discovery_retry_current($cycle,$slot,$provider)['packages']===$packages,'Initial retry set differs');
  pipeline_save_discovery_outcomes($d,$cycle,[$first],[],$provider);
  $receipt=$submit($packages);
  race_check($receipt['state']==='committed'&&$receipt['processed']===2&&$receipt['applied']===1&&$receipt['superseded']===1,'Partial retry did not settle remaining work');
  race_check($submit($packages)===$receipt,'Exact partially superseded replay changed');
  race_check(pipeline_discovery_retry_current($cycle,$slot,$provider)['packages']===[],'Partial retry stranded remaining due work');
  $q=$d->prepare('SELECT package,last_cycle,attempts FROM pipeline_discovery_issues WHERE provider=? ORDER BY package');$q->execute([$provider]);$saved=$q->fetchAll();
  race_check(count($saved)===1&&$saved[0]['package']===$second&&(int)$saved[0]['last_cycle']===$cycle&&(int)$saved[0]['attempts']===2,'Resolved item resurrected or remaining result not saved exactly once');
  // A concurrent unresolved observation moves the issue into this cycle instead of deleting it.
  pipeline_save_discovery_outcomes($d,47,[],[$first=>$issue($first)],$provider);
  pipeline_save_discovery_outcomes($d,$cycle,[],[$first=>$issue($first)],$provider);
  $before=$d->query('SELECT * FROM pipeline_discovery_issues ORDER BY provider,package')->fetchAll();
  race_check($submit([$first])===['state'=>'superseded','processed'=>0],'Rechecked concurrent work crashed retry');
  race_check($d->query('SELECT * FROM pipeline_discovery_issues ORDER BY provider,package')->fetchAll()===$before,'Stale result overwrote newer observation');
  $rejected=false;try{$submit([$first],12);}catch(InvalidArgumentException $e){$rejected=true;}
  race_check($rejected,'Wrong worker slot accepted');
  race_check(pipeline_discovery_retry_current($cycle,$slot,$provider)['packages']===[],'Same-cycle observation retried');
 }
 echo json_encode(['ok'=>true,'both_providers'=>true,'resolved_and_rechecked_races'=>true,'partial_batch_preserved'=>true,'exact_replay'=>true,'wrong_slot_rejected'=>true,'temporary_pipeline_tables_only'=>true,'all_writes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
