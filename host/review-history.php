<?php
declare(strict_types=1);require_once __DIR__.'/bootstrap.php';require_once __DIR__.'/transactions.php';
/** Parent metric writer holds the game lock; retain the newest verified observation per UTC day. */
function v2_save_review_sample(int $gameId,int $count,int $at,string $source):bool {
 $d=catalog_v2_db();if(!$d->inTransaction())throw new LogicException('Review history requires the parent transaction');
 if($gameId<1||$count<0||$count>9007199254740991||$at<1063324800||$at>time()+300||!in_array($source,['steam_store_summary','steam_reviews','steamspy_reviews'],true))throw new InvalidArgumentException('Invalid review observation');
 $day=intdiv($at,86400);$q=$d->prepare('SELECT observed_at,total_reviews,source FROM review_samples WHERE game_id=? AND sample_day=? FOR UPDATE');$q->execute([$gameId,$day]);$saved=$q->fetch();
 if($saved){$old=(int)$saved['observed_at'];if($at<$old)return false;if($at===$old){if((int)$saved['total_reviews']!==$count||$saved['source']!==$source)throw new InvalidArgumentException('Conflicting review observation');return false;}}
 $d->prepare('INSERT INTO review_samples(game_id,sample_day,observed_at,total_reviews,source) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=VALUES(observed_at),total_reviews=VALUES(total_reviews),source=VALUES(source)')->execute([$gameId,$day,$at,$count,$source]);if(!$saved)v2_compact_review_history($gameId);return true;
}
function v2_review_history_read(string $package,?int $gameId=null):array {
 $d=catalog_v2_db();$out=['package'=>$package,'metric'=>'reviews','revision'=>0,'points'=>[],'source'=>'uploaded'];
 if($gameId===null){$q=$d->prepare("SELECT id FROM games WHERE package=? AND platform='windows'");$q->execute([$package]);$id=$q->fetchColumn();if($id===false)return $out;$gameId=(int)$id;}
 $q=$d->prepare('SELECT observed_at,total_reviews,source FROM review_samples WHERE game_id=? ORDER BY sample_day DESC LIMIT 4096');$q->execute([$gameId]);
 foreach(array_reverse($q->fetchAll()) as $r){$at=(int)$r['observed_at'];$out['revision']=max($out['revision'],$at);$out['points'][]=['observed_at'=>$at,'total'=>(int)$r['total_reviews'],'period'=>1,'source'=>$r['source']];}
 return $out;
}

/** Keep90 daily days, then the latest actual observation of each older UTC week. */
function v2_compact_review_history(int $gameId,?int $now=null):int {
 $d=catalog_v2_db();if(!$d->inTransaction())throw new LogicException('Review compaction requires parent lock');$cutoff=intdiv($now??time(),86400)-89;
 $q=$d->prepare('SELECT MAX(sample_day) FROM review_samples WHERE game_id=? AND sample_day<? GROUP BY FLOOR((sample_day+3)/7)');$q->execute([$gameId,$cutoff]);$keep=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));if(!$keep)return 0;
 $marks=implode(',',array_fill(0,count($keep),'?'));$q=$d->prepare("DELETE FROM review_samples WHERE game_id=? AND sample_day<? AND sample_day NOT IN ($marks)");$q->execute(array_merge([$gameId,$cutoff],$keep));return $q->rowCount();
}
