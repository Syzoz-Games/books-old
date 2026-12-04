<?php
declare(strict_types=1);require_once __DIR__.'/pipeline-claims.php';require_once __DIR__.'/update-envelope.php';require_once __DIR__.'/pipeline-issues.php';
function pipeline_validate_play_coverage(array $records,array $packages):void {
 if(!$records||array_is_list($records))throw new InvalidArgumentException('Expected keyed Play records');
 $actual=array_keys($records);sort($actual,SORT_STRING);sort($packages,SORT_STRING);
 if($actual!==$packages)throw new InvalidArgumentException('Submission must cover exactly the claimed packages');
 foreach($records as $package=>$record){
  if(!is_array($record))throw new InvalidArgumentException('Invalid Play record');
  if(($record['availability']??null)==='removed'){
   // Transport accepts only the parser's explicit, identified not-found outcome.
   if(($record['evidence']??null)!=='play_rpc_not_found')throw new InvalidArgumentException('Removal requires explicit Play not-found evidence');
  }elseif(($record['play']['package']??null)!==$package)throw new InvalidArgumentException('Mismatched listing identity');
 }
}
/** A data-validation failure must not make every later worker retry the same batch.
 * Savepoints undo ALL writes, including history and generations, before isolation.
 * Identity/coverage checks run before this helper; infrastructure failures still retry.
 */
function pipeline_apply_play_records(array &$records,array &$deferred):array {
 if(!$records)return [];
 $d=catalog_v2_db();if(!$d->inTransaction())throw new LogicException('Batch recovery requires a transaction');
 $apply=static fn(array $rows)=>v2_apply_update_envelope(['schema'=>1,'kind'=>'google_play','details_mode'=>'worker_patch','records'=>$rows]);
 $d->exec('SAVEPOINT play_batch_validation');
 try{$result=$apply($records);$d->exec('RELEASE SAVEPOINT play_batch_validation');return $result;}
 catch(InvalidArgumentException $e){$d->exec('ROLLBACK TO SAVEPOINT play_batch_validation');}
 foreach($records as $package=>$record){
  try{$apply([$package=>$record]);}
  catch(InvalidArgumentException $e){
   $deferred[$package]=['code'=>'host_record_validation','checked_at'=>time(),'error_class'=>get_class($e),'file'=>basename($e->getFile()),'line'=>$e->getLine()];
   unset($records[$package]);
   error_log('Catalog record deferred: '.$package.' '.basename($e->getFile()).':'.$e->getLine());
  }
  finally{$d->exec('ROLLBACK TO SAVEPOINT play_batch_validation');}
 }
 $d->exec('RELEASE SAVEPOINT play_batch_validation');
 return $records?$apply($records):[];
}
function pipeline_submit_play(int $cycle,int $batch,string $token,array $records,array $deferred=[]):array {
 return pipeline_commit_claim($cycle,'google_play',$batch,$token,['records'=>$records,'deferred'=>$deferred],function(array $payload,array $ids)use($cycle){
  $records=$payload['records'];$deferred=$payload['deferred'];$d=catalog_v2_db();$marks=implode(',',array_fill(0,count($ids),'?'));$q=$d->prepare("SELECT id,package FROM games WHERE platform='mobile' AND id IN ($marks)");$q->execute($ids);$games=$q->fetchAll();$packages=array_column($games,'package');
  if(count($packages)!==count($ids))throw new RuntimeException('Claim identity changed');pipeline_validate_outcomes('google_play',$packages,array_keys($records),$deferred);if($records)pipeline_validate_play_coverage($records,array_keys($records));
  $result=pipeline_apply_play_records($records,$deferred);
  return $result+pipeline_save_outcomes($d,$cycle,'google_play',$games,array_keys($records),$deferred);
 });
}
function pipeline_submit_steam(int $cycle,int $batch,string $token,array $payload):array {
 return pipeline_commit_claim($cycle,'steam',$batch,$token,$payload,function(array $payload,array $ids)use($cycle){
  $rows=$payload['records']??null;$details=$payload['details']??null;$at=$payload['checked_at']??null;$deferred=$payload['deferred']??[];if(!is_array($deferred))throw new InvalidArgumentException('Invalid deferred outcomes');
  if(!is_array($rows)||!array_is_list($rows)||count($rows)>50||!is_array($details)||!array_is_list($details)||!is_int($at)||$at<1||$at>time()+300)throw new InvalidArgumentException('Invalid Steam submission');
  $marks=implode(',',array_fill(0,count($ids),'?'));$q=catalog_v2_db()->prepare("SELECT id,package FROM games WHERE platform='windows' AND id IN ($marks)");$q->execute($ids);$games=$q->fetchAll();$packages=array_column($games,'package');
  $actual=[];foreach($rows as $r){if(!is_array($r)||!is_int($r['appid']??null))throw new InvalidArgumentException('Invalid Steam record');$actual[]='steam:'.$r['appid'];}
  sort($actual,SORT_STRING);sort($packages,SORT_STRING);if(count($ids)!==count($packages))throw new InvalidArgumentException('Claim identity changed');pipeline_validate_outcomes('steam',$packages,$actual,$deferred);
  $detailIds=[];foreach($details as $detail){if(!is_array($detail)||!is_int($detail['appid']??null)||($detail['checked_at']??null)!==$at)throw new InvalidArgumentException('Invalid Steam detail identity/time');$detailIds[]='steam:'.$detail['appid'];}sort($detailIds,SORT_STRING);if($detailIds!==$actual)throw new InvalidArgumentException('Steam detail coverage incomplete');
  $samples=[];foreach($rows as $r){if(isset($r['installs'])){$samples[]=['package'=>'steam:'.$r['appid'],'revision'=>$r['installs_checked_at']??null,'points'=>[['observed_at'=>$r['installs_checked_at']??null,'total_installs'=>$r['installs'],'period'=>1]]];}}
  $envelope=['schema'=>1,'kind'=>'steam','checked_at'=>$at,'records'=>$rows,'details'=>$details];if($samples)$envelope['history']=['schema'=>1,'mode'=>'merge','games'=>$samples];
  $result=$rows?v2_apply_update_envelope($envelope):[];return $result+pipeline_save_outcomes(catalog_v2_db(),$cycle,'steam',$games,$actual,$deferred);
 });
}
