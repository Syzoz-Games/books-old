<?php
declare(strict_types=1);
/** Preferred-source evidence is independent of completed Google region searches. */
function spy_validate_check(array $check):void {
 if(array_diff(array_keys($check),['state','reason','checked_at','release'])||!in_array($check['state']??null,['found','missing','retry'],true)||!is_int($check['checked_at']??null)||$check['checked_at']<1||$check['checked_at']>time()+300||!is_string($check['reason']??null))throw new InvalidArgumentException('Invalid AppStoreSpy outcome');
 $reason=$check['reason'];$state=$check['state'];
 if(($state==='found'&&$reason!=='released')||($state==='missing'&&!in_array($reason,['not_found','no_date'],true))||($state==='retry'&&!in_array($reason,['budget','cooldown','network','invalid_response'],true)&&!preg_match('/^http_[1-5][0-9]{2}$/D',$reason)))throw new InvalidArgumentException('Invalid AppStoreSpy outcome reason');
 if(isset($check['release'])){
  $r=$check['release'];
  if($state!=='found'||!is_array($r)||array_diff(array_keys($r),['release_ts','release_date','release_source'])||($r['release_source']??null)!=='appstorespy'||!is_int($r['release_ts']??null)||$r['release_ts']<1||$r['release_ts']>time()+300||($r['release_date']??null)!==gmdate('Y-m-d',$r['release_ts']))throw new InvalidArgumentException('Invalid AppStoreSpy date');
 }
}
function spy_record_check(PDO $d,int $id,string $package,array $check,int $deferCycle=0):bool {
 spy_validate_check($check);
 if(!$d->inTransaction())throw new LogicException('Preferred-source evidence requires transaction');
 $q=$d->prepare('SELECT checked_at FROM play_appstorespy_checks WHERE game_id=? FOR UPDATE');$q->execute([$id]);$old=$q->fetchColumn();
 if($old!==false&&(int)$old>=$check['checked_at'])return false;
 $d->prepare('INSERT INTO play_appstorespy_checks(game_id,worker_slot,state,reason,checked_at,retry_after_cycle,attempts) VALUES(?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE state=VALUES(state),reason=VALUES(reason),checked_at=VALUES(checked_at),retry_after_cycle=VALUES(retry_after_cycle),attempts=attempts+1')->execute([$id,crc32($package)%60,$check['state'],$check['reason'],$check['checked_at'],$check['state']==='retry'?$deferCycle:0]);
 return true;
}
function spy_retry_current(PDO $d,int $cycle,int $slot):array {
 $q=$d->prepare("SELECT g.package FROM play_appstorespy_checks s JOIN games g ON g.id=s.game_id WHERE s.state='retry' AND s.worker_slot=? AND s.retry_after_cycle<? AND g.platform='mobile' AND g.availability='live' ORDER BY s.game_id LIMIT 50");$q->execute([$slot,$cycle]);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function spy_retry_status(PDO $d,int $cycle):array {
 $q=$d->prepare("SELECT COUNT(*) pending,COALESCE(SUM(s.retry_after_cycle<?),0) due FROM play_appstorespy_checks s JOIN games g ON g.id=s.game_id WHERE s.state='retry' AND g.platform='mobile' AND g.availability='live'");$q->execute([$cycle]);return $q->fetch();
}
/** Shared by authenticated workers and explicit operator repairs. */
function spy_apply_checks(PDO $d,array $results,int $cycle,int $slot):array {
 require_once __DIR__.'/mobile-metrics-update.php';require_once __DIR__.'/generation.php';
 if(!$d->inTransaction()||!$results||array_is_list($results)||count($results)>50||$slot<0||$slot>=60)throw new InvalidArgumentException('Invalid preferred-source submission');
 $out=['state'=>'committed','found'=>0,'missing'=>0,'retry'=>0,'stale'=>0];$changed=false;ksort($results,SORT_STRING);
 foreach($results as $package=>$check){
  if(!is_string($package)||!is_array($check)||crc32($package)%60!==$slot)throw new InvalidArgumentException('Wrong preferred-source slot');
  spy_validate_check($check);if($check['state']==='found'&&!isset($check['release']))throw new InvalidArgumentException('Found outcome requires date');
  $q=$d->prepare("SELECT id FROM games WHERE package=? AND platform='mobile' AND availability='live' FOR UPDATE");$q->execute([$package]);$id=$q->fetchColumn();if($id===false)throw new InvalidArgumentException('Unknown live preferred-source game');$id=(int)$id;
  if(!spy_record_check($d,$id,$package,$check,$cycle)){
   // A cached result can predate a later budget failure. Preserve the newer
   // evidence and retry next cycle instead of spinning on this same cache row.
   $d->prepare("UPDATE play_appstorespy_checks SET retry_after_cycle=GREATEST(retry_after_cycle,?) WHERE game_id=? AND state='retry'")->execute([$cycle,$id]);
   $out['stale']++;continue;
  }
  if($check['state']==='found'){$r=v2_update_play_metrics($id,['checked_at'=>$check['checked_at'],'release_ts'=>$check['release']['release_ts'],'release_source'=>'appstorespy']);$changed=$changed||(bool)$r['applied'];}
  $out[$check['state']]++;
 }
 if($changed)$out['catalog_generation']=v2_advance_catalog_generation(true,true);
 return $out;
}
