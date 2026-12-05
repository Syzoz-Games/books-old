<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';require __DIR__.'/pipeline-issues.php';
$d=catalog_v2_db();if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
$ddl=$d->query('SHOW CREATE TABLE pipeline_observation_issues')->fetch(PDO::FETCH_NUM)[1];$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
function batch_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$games=[];$issues=[];$at=time()-20;for($i=1;$i<=50;$i++){$p='com.batch.test'.$i;$games[]=['id'=>$i,'package'=>$p];$issues[$p]=['code'=>'play_country_unconfirmed','checked_at'=>$at];}
$d->beginTransaction();
try{
 $queries=static fn(string $kind='Com_insert')=>(int)$d->query("SHOW SESSION STATUS LIKE '".$kind."'")->fetch(PDO::FETCH_NUM)[1];
 $before=$queries();$start=microtime(true);$r=pipeline_save_outcomes($d,51,'google_play',$games,[],$issues);$elapsed=microtime(true)-$start;
 batch_check($queries()-$before===1,'Expected one statement for fifty deferred observations');
 batch_check($r===['updated_observations'=>0,'deferred_observations'=>50],'Receipt differs');
 $first=$d->query('SELECT * FROM pipeline_observation_issues ORDER BY game_id')->fetchAll();batch_check(count($first)===50,'Missing issue');
 foreach($issues as &$issue)$issue['checked_at']=$at+10;unset($issue);
 pipeline_save_outcomes($d,52,'google_play',$games,[],array_slice($issues,0,25,true));
 $rows=$d->query('SELECT * FROM pipeline_observation_issues ORDER BY game_id')->fetchAll();foreach($rows as $i=>$row){batch_check((int)$row['first_seen']===$at,'First observation changed');batch_check((int)$row['attempts']===($i<25?2:1),'Attempt counter differs');batch_check((int)$row['last_seen']===($i<25?$at+10:$at),'Last observation differs');}
 $before=$queries('Com_delete');pipeline_save_outcomes($d,52,'google_play',$games,array_keys(array_slice($issues,0,25,true)),[]);batch_check($queries('Com_delete')-$before===1,'Success cleanup not batched');batch_check((int)$d->query('SELECT COUNT(*) FROM pipeline_observation_issues')->fetchColumn()===25,'Success cleanup removed wrong rows');
 $saved=$d->query('SELECT * FROM pipeline_observation_issues ORDER BY game_id')->fetchAll();$bad=['com.batch.test50'=>['code'=>'play_country_unconfirmed','checked_at'=>$at,'oversized'=>str_repeat('x',2000)]];
 try{pipeline_save_outcomes($d,52,'google_play',$games,['com.batch.test49'],$bad);throw new LogicException('Oversized accepted');}catch(InvalidArgumentException $e){}
 batch_check($saved===$d->query('SELECT * FROM pipeline_observation_issues ORDER BY game_id')->fetchAll(),'Validation partially erased existing issues');
 echo json_encode(['ok'=>true,'games'=>50,'deferred_statement_count'=>1,'seconds'=>$elapsed,'first_seen_preserved'=>true,'attempts_preserved'=>true,'success_deletes_only_its_ids'=>true,'validation_before_mutation'=>true,'rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
