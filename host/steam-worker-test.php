<?php
declare(strict_types=1);require __DIR__.'/pipeline-protocol.php';require __DIR__.'/steam-catalog-write.php';
function check_steam(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
$d=catalog_v2_db();$now=time();$appid=random_int(4200000000,4290000000);$package='steam:'.$appid;
$q=$d->prepare('SELECT id FROM games WHERE package=?');$q->execute([$package]);check_steam($q->fetchColumn()===false,'Fixture collision');
$row=['appid'=>$appid,'name'=>'Pipeline fixture','type'=>'game','windows'=>true,'developer'=>'Fixture developer','rating'=>4.5,'rating_count'=>10,'rating_source'=>'steam_store_summary','rating_checked_at'=>$now-100];
$detail=['schema'=>1,'appid'=>$appid,'checked_at'=>$now-100,'description'=>'Saved description','screenshots'=>['https://example.com/first.png']];
$d->beginTransaction();
try{
 v2_apply_steam_catalog_batch([$row],$now-100,[$detail]);$q=$d->prepare('SELECT id FROM games WHERE package=?');$q->execute([$package]);$id=(int)$q->fetchColumn();
 $control=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();check_steam($control['active_cycle']===null,'Production cycle active');
 $d->prepare("INSERT INTO pipeline_cycles(state,created_at) VALUES('steam',?)")->execute([$now]);$cycle=(int)$d->lastInsertId();$d->prepare('UPDATE pipeline_control SET active_cycle=?,paused=0 WHERE id=1')->execute([$cycle]);
 $token=str_repeat('a',64);$d->prepare("INSERT INTO pipeline_batches(cycle_id,provider,game_ids,lease_token,lease_until) VALUES(?,'steam',?,?,?)")->execute([$cycle,json_encode([$id]),$token,$now+600]);$batch=(int)$d->lastInsertId();
 $row['name']='Renamed fixture';$row['developer']='Updated developer';$row['rating']=null;$row['rating_count']=0;$row['rating_checked_at']=$now-50;
 $patch=['schema'=>2,'action'=>'submit','cycle'=>$cycle,'provider'=>'steam','batch'=>$batch,'lease_token'=>$token,'records'=>[$row],'checked_at'=>$now-50,'details'=>[['schema'=>1,'appid'=>$appid,'checked_at'=>$now-50]]];
 $receipt=pipeline_request($patch);check_steam($receipt['state']==='committed','Not committed');check_steam(pipeline_request($patch)===$receipt,'Replay differs');
 $q=$d->prepare('SELECT g.title,g.developer,m.rating,m.rating_count,x.description FROM games g JOIN game_metrics m ON m.game_id=g.id JOIN game_details x ON x.game_id=g.id WHERE g.id=?');$q->execute([$id]);$saved=$q->fetch();
 check_steam($saved['title']==='Renamed fixture'&&$saved['developer']==='Updated developer','Rename failed');check_steam($saved['rating']===null&&(int)$saved['rating_count']===0,'Zero review count not saved');check_steam($saved['description']==='Saved description','Missing description erased saved value');
 $q=$d->prepare("SELECT url FROM game_media WHERE game_id=? AND source='steam' AND kind='screenshot'");$q->execute([$id]);check_steam($q->fetchColumn()==='https://example.com/first.png','Missing media erased screenshot');
 $new=$row;unset($new['rating'],$new['rating_count'],$new['rating_source'],$new['rating_checked_at']);v2_apply_steam_catalog_batch([$new],$now-20);
 $q=$d->prepare('SELECT rating_count FROM game_metrics WHERE game_id=?');$q->execute([$id]);check_steam((int)$q->fetchColumn()===0,'Missing reviews changed zero');
 $history=v2_review_history_read($package,$id);check_steam(count($history['points'])===1&&$history['points'][0]['total']===0,'Daily review zero not recorded');
 v2_save_review_sample($id,8,$now-86400,'steam_store_summary');$history=v2_review_history_read($package,$id);check_steam(count($history['points'])===2&&$history['points'][0]['total']===8,'Prior daily sample missing');
 $oldDay=intdiv($now,86400)-150;$monday=$oldDay-(($oldDay+3)%7);for($i=0;$i<5;$i++)v2_save_review_sample($id,100+$i,($monday+$i)*86400+43200,'steam_store_summary');
 $q=$d->prepare('SELECT total_reviews FROM review_samples WHERE game_id=? AND sample_day<? ORDER BY sample_day');$q->execute([$id,intdiv($now,86400)-90]);check_steam(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))===[104],'Weekly compaction lost latest actual count');
 echo json_encode(['ok'=>true,'canonical_submit'=>true,'zero_reviews'=>true,'daily_review_history'=>true,'weekly_review_retention'=>true,'renames'=>true,'missing_values_preserved'=>true,'exact_replay'=>true]),PHP_EOL;
}finally{$d->rollBack();}
$q=$d->prepare('SELECT COUNT(*) FROM games WHERE package=?');$q->execute([$package]);check_steam((int)$q->fetchColumn()===0,'Fixture escaped rollback');
