<?php
declare(strict_types=1);
require __DIR__.'/pipeline-submit.php';require __DIR__.'/catalog-record-write.php';
function recovery_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();
// Shadow receipt/issue tables so no running worker's leases can be touched.
foreach(['pipeline_batches','pipeline_observation_issues'] as $table){$ddl=$d->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl));}
$d->beginTransaction();
try{
 $now=time();$prefix='com.recovery.test'.bin2hex(random_bytes(6));$a=$prefix.'.good';$b=$prefix.'.bad';$ids=[];
 foreach([$a,$b] as $p){$r=v2_upsert_catalog_record(['provider'=>'google_play','package'=>$p,'checked_at'=>$now-100,'fields'=>['title'=>'Saved title','version'=>'saved version']]);$ids[]=$r['id'];}
 $make=static fn(string $p,string $version)=>['metadata'=>['package_name'=>$p,'title'=>'Updated title','version_name'=>$version],'categories'=>['GAME_PUZZLE'],'commerce'=>[],'play'=>['package'=>$p,'checked_at'=>$now,'source'=>'Google Play · US','install_count'=>123,'rating'=>4.5,'rating_count'=>47]];
 $token=str_repeat('a',64);$batch=0;
 $submit=function(array $records)use($d,$ids,$token,&$batch){$batch++;$d->prepare("INSERT INTO pipeline_batches(id,cycle_id,provider,game_ids,lease_token,lease_until) VALUES(?,1,'google_play',?,?,?)")->execute([$batch,json_encode($ids),$token,time()+600]);return pipeline_submit_play(1,$batch,$token,$records);};
 // Exact observed regression: 208 characters, consisting of 1.9 + 205 spaces.
 $records=[$a=>$make($a,'1.9'.str_repeat(' ',205)),$b=>$make($b,str_repeat('v',200))];
 $r=$submit($records);recovery_check($r['updated_observations']===2&&$r['deferred_observations']===0,'Padded version or 200-char boundary failed');
 $q=$d->prepare('SELECT version FROM game_details WHERE game_id=?');$q->execute([$ids[0]]);recovery_check($q->fetchColumn()==='1.9','Padded version not normalized');
 // Different malformed text: preserve the bad record and commit the valid neighbour.
 $records[$a]['play']['checked_at']=$now+1;$records[$b]['play']['checked_at']=$now+1;
 $records[$a]['metadata']['title']='Good survives';$records[$b]['metadata']['title']='Must not escape';$records[$b]['metadata']['version_name']=str_repeat('v',201);
 $r=$submit($records);recovery_check($r['updated_observations']===1&&$r['deferred_observations']===1,'One invalid record poisoned batch');
 recovery_check(pipeline_submit_play(1,$batch,$token,$records)===$r,'Replay changed receipt');
 $q=$d->prepare('SELECT title FROM games WHERE id=?');$q->execute([$ids[1]]);recovery_check($q->fetchColumn()==='Updated title','Deferred record changed saved title');
 recovery_check((int)$d->query('SELECT MAX(attempts) FROM pipeline_observation_issues')->fetchColumn()===1,'Replay duplicated issue');
 // Numeric failure can occur after core metadata writes: savepoint must undo them.
 $records[$b]['metadata']['version_name']='2.0';$records[$b]['play']['install_count']=-1;
 $r=$submit($records);recovery_check($r['deferred_observations']===1,'Invalid count not isolated');$q->execute([$ids[1]]);recovery_check($q->fetchColumn()==='Updated title','Failed numeric observation leaked metadata');
 // A corrected observation clears the audited issue and resumes this game.
 $records[$b]['play']['install_count']=124;$r=$submit($records);recovery_check($r['updated_observations']===2&&$r['deferred_observations']===0,'Corrected game did not recover');
 recovery_check((int)$d->query('SELECT COUNT(*) FROM pipeline_observation_issues')->fetchColumn()===0,'Recovered issue remained');
 $records[$b]['play']['package']=$a;$rejected=false;try{$submit($records);}catch(InvalidArgumentException $e){$rejected=true;}recovery_check($rejected,'Identity mismatch must not write into another game');
 echo json_encode(['ok'=>true,'padded_208_char_version'=>true,'length_boundaries'=>true,'invalid_count_isolated'=>true,'partial_writes_undone'=>true,'exact_replay'=>true,'corrected_record_recovers'=>true,'identity_protected'=>true,'rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
