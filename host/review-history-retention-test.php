<?php
declare(strict_types=1);require __DIR__.'/review-history.php';
function retention_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();$id=4294967294;$q=$d->prepare('SELECT COUNT(*) FROM review_samples WHERE game_id=?');$q->execute([$id]);retention_check((int)$q->fetchColumn()===0,'Fixture ID already used');$d->beginTransaction();
try{
 $day=intdiv(time(),86400);$offset=min(3600,time()%86400);$now=$day*86400+$offset;
 retention_check(v2_save_review_sample($id,0,$now,'steam_store_summary'),'Zero sample not saved');
 retention_check(!v2_save_review_sample($id,0,$now,'steam_store_summary'),'Exact replay changed');
 retention_check(!v2_save_review_sample($id,50,$now-1,'steam_store_summary'),'Old sample replaced newer zero');
 $bad=false;try{v2_save_review_sample($id,1,$now,'steam_store_summary');}catch(InvalidArgumentException $e){$bad=true;}retention_check($bad,'Conflicting same-time sample accepted');
 $d->prepare('DELETE FROM review_samples WHERE game_id=?')->execute([$id]);$insert=$d->prepare('INSERT INTO review_samples(game_id,sample_day,observed_at,total_reviews,source) VALUES(?,?,?,?,?)');$oldWeeks=[];
 for($age=0;$age<=120;$age++){$at=($day-$age)*86400+$offset;$insert->execute([$id,$day-$age,$at,120-$age,'steam_store_summary']);if($age>=90){$week=gmdate('o-W',$at);$oldWeeks[$week]=max($oldWeeks[$week]??0,$day-$age);}}
 v2_compact_review_history($id,$now);$q=$d->prepare('SELECT sample_day FROM review_samples WHERE game_id=? ORDER BY sample_day');$q->execute([$id]);$days=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));$recent=array_values(array_filter($days,fn($value)=>$value>=$day-89));retention_check(count($recent)===90,'Retention is not exactly90 daily calendar days');
 $old=array_values(array_filter($days,fn($value)=>$value<$day-89));$expected=array_values($oldWeeks);sort($expected,SORT_NUMERIC);retention_check($old===$expected,'Older observations did not retain latest actualUTCweek samples');
 $history=v2_review_history_read('steam:fixture',$id);retention_check(count($history['points'])===count($days),'Reader dropped retained samples');retention_check(array_column($history['points'],'observed_at')===array_values(array_map(fn($v)=>$v*86400+$offset,$days)),'Reader observations not chronological');
 echo json_encode(['ok'=>true,'zero_and_replay'=>true,'stale_and_conflict'=>true,'daily_days'=>90,'utc_week_retention'=>true,'chronological_read'=>true,'rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
