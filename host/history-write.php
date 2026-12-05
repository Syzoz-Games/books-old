<?php
declare(strict_types=1);
require_once __DIR__.'/play-release-policy.php';
require_once __DIR__.'/bootstrap.php';require_once __DIR__.'/transactions.php';require_once __DIR__.'/generation.php';
// Reuse the established upload contract; importing this module performs no SQLite reads or writes.
require_once '/home/syzondmr/apkpure-explorer/install-history.php';
function v2_history_growth(int $id,int $now):void {
 $d=catalog_v2_db();$q=$d->prepare('SELECT observed_at,total_installs FROM install_samples WHERE game_id=? AND observed_at>=? ORDER BY observed_at');$q->execute([$id,$now-30*86400]);$points=$q->fetchAll();$next=null;
 foreach($points as $p){$at=(int)$p['observed_at'];if($at>$now)$next=$next===null?$at:min($next,$at);}
 $windows=[];
 $put=$d->prepare('INSERT INTO growth_rates(game_id,window_days,observed_at,previous_at,gained,days,daily_rate) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=VALUES(observed_at),previous_at=VALUES(previous_at),gained=VALUES(gained),days=VALUES(days),daily_rate=VALUES(daily_rate)');
 foreach([7,30] as $window){$base=null;$last=null;$decrease=false;foreach($points as $point){$at=(int)$point['observed_at'];$total=(int)$point['total_installs'];if($at>$now||$at<$now-$window*86400)continue;$expires=$at+$window*86400+1;$next=$next===null?$expires:min($next,$expires);if($base===null)$base=['at'=>$at,'total'=>$total];if($last!==null&&$total<$last['total'])$decrease=true;$last=['at'=>$at,'total'=>$total];}
  if(!$base||!$last||$decrease||$last['at']<=$base['at']||$last['total']<=$base['total'])continue;
  $gain=$last['total']-$base['total'];$days=($last['at']-$base['at'])/86400;$put->execute([$id,$window,$last['at'],$base['at'],$gain,$days,$gain/$days]);$windows[]=$window;
 }
 $d->prepare('DELETE FROM growth_rates WHERE game_id=?'.($windows?' AND window_days NOT IN ('.implode(',',array_fill(0,count($windows),'?')).')':''))->execute(array_merge([$id],$windows));
 $d->prepare('UPDATE install_history_state SET growth_refresh_at=? WHERE game_id=?')->execute([$next,$id]);
}
function v2_history_receive(array $request,?int $now=null,array $preserveRelease=[]):array {
 $now??=time();$batch=history_validate($request,$now);$d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$batch,$now,$preserveRelease){
  $packages=array_column($batch['games'],'package');$marks=implode(',',array_fill(0,count($packages),'?'));
  $q=$d->prepare('SELECT id,package FROM games WHERE package IN ('.$marks.') ORDER BY id FOR UPDATE');$q->execute($packages);$map=$q->fetchAll(PDO::FETCH_KEY_PAIR);$ids=array_flip($map);if(count($ids)!==count($packages))throw new InvalidArgumentException('Discover every game before uploading its history');
  $beforeGrowth=v2_trends_growth_fingerprint(array_keys($map));
  // Games are locked above: fetch history clocks and earliest samples once for
  // the batch, instead of three round trips for each individual game.
  $oldStates=[];
  foreach(array_chunk(array_keys($map),500) as $chunk){
   $q=$d->prepare('SELECT g.id,h.revision,HEX(h.payload_hash) payload_hash,h.first_observed_at,(SELECT s.observed_at FROM install_samples s WHERE s.game_id=g.id ORDER BY s.observed_at LIMIT 1) first_sample FROM games g LEFT JOIN install_history_state h ON h.game_id=g.id WHERE g.id IN ('.implode(',',array_fill(0,count($chunk),'?')).')');$q->execute($chunk);
   foreach($q->fetchAll() as $row)$oldStates[(int)$row['id']]=$row;
  }
  $state=$d->prepare('INSERT INTO install_history_state(game_id,revision,payload_hash,uploaded_at) VALUES(?,?,UNHEX(?),?) ON DUPLICATE KEY UPDATE revision=VALUES(revision),payload_hash=VALUES(payload_hash),uploaded_at=VALUES(uploaded_at)');
  $clear=$d->prepare('DELETE FROM install_samples WHERE game_id=?');$clearDays=$d->prepare('DELETE FROM install_samples WHERE game_id=? AND observed_at>=? AND observed_at<?');$saved=0;$skipped=0;$samples=0;
  foreach($batch['games'] as $game){$id=(int)$ids[$game['package']];$old=$oldStates[$id];
   if($old['revision']!==null&&$game['revision']<(int)$old['revision']){$skipped++;continue;}
   if($old['revision']!==null&&$game['revision']===(int)$old['revision']){if(!hash_equals(strtolower($old['payload_hash']),$game['hash']))throw new DomainException('Revision already used for different history.');$skipped++;continue;}
   $explicitClear=$batch['mode']==='replace'&&!$game['points'];
   $times=array_filter([$old['first_observed_at'],$old['first_sample'],$game['points']?min(array_column($game['points'],'observed_at')):null],static fn($v)=>$v!==null&&(int)$v>0);
   $earliest=$explicitClear||!$times?null:min(array_map('intval',$times));
   if($batch['mode']==='replace')$clear->execute([$id]);else{
    // Merge only supplied UTC days. Consolidate consecutive days to bounded range deletes.
    $start=null;$end=null;foreach($game['points'] as $point){$day=intdiv($point['observed_at'],86400)*86400;if($start===null){$start=$day;$end=$day+86400;}elseif($day===$end)$end+=86400;else{$clearDays->execute([$id,$start,$end]);$start=$day;$end=$day+86400;}}if($start!==null)$clearDays->execute([$id,$start,$end]);
   }
   foreach(array_chunk($game['points'],200) as $chunk){$values=[];foreach($chunk as $point)array_push($values,$id,$point['observed_at'],$point['total_installs'],$point['period']);$d->prepare('INSERT INTO install_samples(game_id,observed_at,total_installs,period) VALUES '.implode(',',array_fill(0,count($chunk),'(?,?,?,?)')))->execute($values);}
   $state->execute([$id,$game['revision'],$game['hash'],$now]);if($explicitClear)$d->prepare('UPDATE install_history_state SET first_observed_at=NULL WHERE game_id=?')->execute([$id]);else v2_save_chart_first_observed($d,$id,$earliest);if(!isset($preserveRelease[$id]))v2_resolve_play_release($d,$id);v2_history_growth($id,$now);$saved++;$samples+=count($game['points']);
  }
  if($saved>0&&$beforeGrowth!==v2_trends_growth_fingerprint(array_keys($map)))v2_advance_trends_growth();
  return ['saved_games'=>$saved,'skipped_games'=>$skipped,'saved_observations'=>$samples,'mode'=>$batch['mode']];
 });
}
