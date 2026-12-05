<?php
declare(strict_types=1);
require_once __DIR__.'/appstorespy-checks.php';

function play_release_regions():array {
 static $data=null;
 if($data===null){
  $data=json_decode(file_get_contents(__DIR__.'/play-release-regions.json'),true,32,JSON_THROW_ON_ERROR);
  $preferred=['US','GB','BR','IN','ID','JP','KR','DE'];
  $data['regions']=array_merge($preferred,array_values(array_diff($data['regions'],$preferred)));
 }
 return $data;
}
function play_release_validate_region_version(string $version):void {
 if($version!==play_release_regions()['source_version'])throw new InvalidArgumentException('Release region version mismatch');
}
/** Called only for a newly accepted, live Play catalog observation. */
function play_release_enqueue(PDO $d,int $id,string $package,string $revision):void {
 $q=$d->prepare('SELECT store_release_ts,release_basis FROM games WHERE id=?');$q->execute([$id]);$g=$q->fetch();
 if(!$g||$g['store_release_ts']!==null||$g['release_basis']==='store')return;
 $version=play_release_regions()['source_version'];
 $q=$d->prepare('SELECT * FROM play_release_search WHERE game_id=? FOR UPDATE');$q->execute([$id]);$saved=$q->fetch();
 if(!$saved){
  $d->prepare('INSERT INTO play_release_search(game_id,worker_slot,region_version,listing_revision) VALUES(?,?,?,?)')->execute([$id,crc32($package)%60,$version,$revision]);
 }elseif($saved['region_version']!==$version||$saved['listing_revision']!==$revision||($saved['completed_at']!==null&&(int)$saved['completed_at']<time()-30*86400)){
  $d->prepare('UPDATE play_release_search SET region_version=?,listing_revision=?,next_region=0,retry_after_cycle=0,completed_at=NULL,last_checked_at=NULL WHERE game_id=?')->execute([$version,$revision,$id]);
 }
}
function play_release_search_pending(PDO $d,int $id):bool {
 $q=$d->prepare('SELECT completed_at FROM play_release_search WHERE game_id=?');$q->execute([$id]);$r=$q->fetch();
 return $r&&$r['completed_at']===null;
}
function pipeline_release_current(int $cycle,int $slot,string $version):array {
 pipeline_validate_retry_slot($slot);play_release_validate_region_version($version);pipeline_require_active($cycle,'google_play');
 $spy=spy_retry_current(catalog_v2_db(),$cycle,$slot);if($spy)return ['games'=>$spy,'appstorespy_only'=>true];
 $q=catalog_v2_db()->prepare("SELECT g.package,s.next_region,s.listing_revision FROM play_release_search s JOIN games g ON g.id=s.game_id WHERE s.worker_slot=? AND s.region_version=? AND s.completed_at IS NULL AND s.retry_after_cycle<? AND g.platform='mobile' AND g.availability='live' AND g.store_release_ts IS NULL AND g.release_basis!='store' ORDER BY s.next_region,g.package LIMIT 50");
 $q->execute([$slot,$version,$cycle]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
 if(!$rows)return ['games'=>[]];
 $start=(int)$rows[0]['next_region'];$games=[];foreach($rows as $row)if((int)$row['next_region']===$start)$games[]=['package'=>$row['package'],'listing_revision'=>$row['listing_revision']];
 return ['games'=>$games,'next_region'=>$start];
}
function pipeline_release_status(int $cycle):array {
 $q=catalog_v2_db()->prepare("SELECT COUNT(*) pending,COALESCE(SUM(s.retry_after_cycle<?),0) due FROM play_release_search s JOIN games g ON g.id=s.game_id WHERE s.completed_at IS NULL AND g.platform='mobile' AND g.availability='live' AND g.store_release_ts IS NULL AND g.release_basis!='store'");
 $q->execute([$cycle]);$r=$q->fetch();$spy=spy_retry_status(catalog_v2_db(),$cycle);return ['pending'=>(int)$r['pending']+(int)$spy['pending'],'due'=>(int)$r['due']+(int)$spy['due']];
}
function pipeline_release_submit(int $cycle,int $slot,string $version,int $start,int $at,array $results):array {
 // Standalone release checkpoints do not pass through the full catalog writer.
 // Load both helpers explicitly, including for progress without a found date.
 require_once __DIR__.'/mobile-metrics-update.php';require_once __DIR__.'/play-release-policy.php';
 pipeline_validate_retry_slot($slot);play_release_validate_region_version($version);$count=count(play_release_regions()['regions']);
 if($start<0||$start>=$count||$at<1||$at>time()+300||!$results||array_is_list($results)||count($results)>50)throw new InvalidArgumentException('Invalid release progress');
 foreach($results as $package=>$r){
  if(!is_string($package)||strlen($package)>250||!preg_match('/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/D',$package)||!is_array($r)||array_diff(array_keys($r),['next_region','release_ts','release_source','unavailable','listing_revision'])||!is_string($r['listing_revision']??null)||strlen($r['listing_revision'])>100)throw new InvalidArgumentException('Invalid release result');
  $next=$r['next_region']??null;$unavailable=$r['unavailable']??false;$release=$r['release_ts']??null;
  $spy=($r['release_source']??null)==='appstorespy';
  if(isset($r['release_source'])&&(!$spy||$release===null))throw new InvalidArgumentException('Invalid release source');
  if(!is_int($next)||$next<$start||$next>min($count,$start+8)||!is_bool($unavailable)||($next===$start&&!$unavailable&&!$spy)||($unavailable&&($release!==null||$next===$count))||($release!==null&&(!is_int($release)||$release<1||$release>time()+300||($next===$start&&!$spy))))throw new InvalidArgumentException('Invalid release result');
 }
 ksort($results,SORT_STRING);$hash=hash('sha256',json_encode([$slot,$version,$start,$at,$results],JSON_THROW_ON_ERROR));$d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$cycle,$slot,$version,$start,$at,$results,$count,$hash){
  pipeline_require_active($cycle,'google_play');
  $q=$d->prepare('SELECT receipt FROM play_release_search_receipts WHERE cycle_id=? AND payload_hash=?');$q->execute([$cycle,$hash]);$old=$q->fetchColumn();if($old!==false)return json_decode($old,true,32,JSON_THROW_ON_ERROR);
  $out=['state'=>'committed','found'=>0,'exhausted'=>0,'deferred'=>0,'progressed'=>0];$changed=false;
  foreach($results as $package=>$result){
   $q=$d->prepare('SELECT g.id,g.store_release_ts,g.release_basis,s.* FROM games g JOIN play_release_search s ON s.game_id=g.id WHERE g.package=? FOR UPDATE');$q->execute([$package]);$r=$q->fetch();
   if(!$r||(int)$r['worker_slot']!==$slot||$r['region_version']!==$version||$r['listing_revision']!==$result['listing_revision']||(int)$r['next_region']!==$start||$r['completed_at']!==null||(int)$r['retry_after_cycle']>=$cycle)throw new InvalidArgumentException('Stale or unowned release progress');
   $id=(int)$r['game_id'];$next=$result['next_region'];$found=isset($result['release_ts']);$exhausted=$next===$count&&!$found;$deferred=$result['unavailable']??false;
   if($found){$metrics=v2_update_play_metrics($id,['checked_at'=>$at,'release_ts'=>$result['release_ts'],'release_source'=>$result['release_source']??'google_play']);$changed=$changed||(bool)$metrics['applied'];}
   $d->prepare('UPDATE play_release_search SET next_region=?,retry_after_cycle=?,completed_at=?,last_checked_at=? WHERE game_id=?')->execute([$next,$deferred?$cycle:0,($found||$exhausted)?$at:null,$at,$id]);
   $resolved=v2_resolve_play_release($d,$id);$changed=$changed||$resolved;
   $out['found']+=(int)$found;$out['exhausted']+=(int)$exhausted;$out['deferred']+=(int)$deferred;$out['progressed']+=(int)($next>$start);
  }
  if($changed){require_once __DIR__.'/generation.php';$out['catalog_generation']=v2_advance_catalog_generation(true,true);}
  $d->prepare('INSERT INTO play_release_search_receipts(cycle_id,payload_hash,receipt) VALUES(?,?,?)')->execute([$cycle,$hash,json_encode($out,JSON_THROW_ON_ERROR)]);return $out;
 });
}
