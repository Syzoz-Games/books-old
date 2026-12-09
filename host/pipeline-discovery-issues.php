<?php
declare(strict_types=1);
require_once __DIR__.'/pipeline-issues.php';
/** Missing categories are unresolved observations, never removals or non-game evidence. */
function pipeline_validate_discovery_deferred(array $deferred):void {
 foreach($deferred as $p=>$r){
  if(!is_string($p)||strlen($p)>250||!preg_match('/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/D',$p)
     ||!is_array($r)||array_diff(array_keys($r),['code','checked_at','country_availability'])||!in_array($r['code']??null,['play_category_unavailable','play_country_unconfirmed'],true)
     ||!is_int($r['checked_at']??null)||$r['checked_at']<1||$r['checked_at']>time()+300)
   throw new InvalidArgumentException('Invalid deferred discovery observation');
  if(array_key_exists('country_availability',$r)){
   if($r['code']!=='play_country_unconfirmed')throw new InvalidArgumentException('Country evidence requires country outcome');
   v2_play_partial_country_evidence($p,$r['country_availability'],$r['checked_at']);
  }
 }
}
function pipeline_save_discovery_outcomes(PDO $d,int $cycle,array $resolved,array $deferred,string $provider='google_play'):void {
 pipeline_provider($provider);
 if($resolved){$marks=implode(',',array_fill(0,count($resolved),'?'));$d->prepare("DELETE FROM pipeline_discovery_issues WHERE provider=? AND package IN ($marks)")->execute(array_merge([$provider],array_values($resolved)));}
 foreach($deferred as $p=>$r){
  $d->prepare("INSERT INTO pipeline_discovery_issues(provider,package,retry_slot,last_cycle,code,first_seen,last_seen,evidence) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE last_cycle=VALUES(last_cycle),code=VALUES(code),last_seen=VALUES(last_seen),attempts=attempts+1,evidence=VALUES(evidence)")
    ->execute([$provider,$p,crc32($p)%60,$cycle,$r['code'],$r['checked_at'],$r['checked_at'],json_encode($r,JSON_THROW_ON_ERROR)]);
 }
}
function pipeline_validate_retry_slot(int $slot):void {
 if($slot<0||$slot>=60)throw new InvalidArgumentException('Invalid retry worker slot');
}
/** Checked under the submit transaction; normal discovery can supersede a retry. */
function pipeline_discovery_retry_due_packages(PDO $d,int $cycle,string $provider,int $slot,array $packages):array {
 foreach($packages as $p)if(crc32($p)%60!==$slot)throw new InvalidArgumentException('Unowned discovery retry');
 $marks=implode(',',array_fill(0,count($packages),'?'));
 $q=$d->prepare("SELECT package FROM pipeline_discovery_issues WHERE provider=? AND retry_slot=? AND last_cycle<? AND package IN ($marks) ORDER BY package FOR UPDATE");
 $q->execute(array_merge([$provider,$slot,$cycle],$packages));
 return $q->fetchAll(PDO::FETCH_COLUMN);
}
function pipeline_discovery_retry_current(int $cycle,int $slot,string $provider='google_play'):array {
 pipeline_validate_retry_slot($slot);pipeline_require_active($cycle,$provider);
 $q=catalog_v2_db()->prepare("SELECT package FROM pipeline_discovery_issues WHERE provider=? AND retry_slot=? AND last_cycle<? ORDER BY package LIMIT 50");
 $q->execute([$provider,$slot,$cycle]);return ['packages'=>$q->fetchAll(PDO::FETCH_COLUMN)];
}

function pipeline_apply_steam_discovery_outcomes(int $cycle,array $packages,array $records,array $details,array $excluded,int $at):array {
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$cycle,$packages,$records,$details,$excluded,$at){
  $result=$records?v2_apply_update_envelope(['schema'=>1,'kind'=>'steam','checked_at'=>$at,'records'=>$records,'details'=>$details]):[];
  $deferred=[];foreach($excluded as $p=>$e)if(in_array($e['evidence']??null,['steam_title_unavailable','steam_platform_unavailable','steam_identity_alias'],true))$deferred[$p]=['code'=>$e['evidence'],'checked_at'=>$at]+array_intersect_key($e,array_flip(['canonical_appid','store_url_path']));
  pipeline_save_discovery_outcomes($d,$cycle,array_values(array_diff($packages,array_keys($deferred))),$deferred,'steam');
  return $result+['excluded_rows'=>count($excluded)-count($deferred),'deferred_discovery_observations'=>count($deferred)];
 });
}
function pipeline_steam_discovery_retry_submit(int $cycle,int $slot,array $packages,array $records,array $details,array $excluded,int $at):array {
 pipeline_validate_retry_slot($slot);pipeline_validate_steam_outcomes($packages,$records,$details,$excluded,$at);
 // Unlike normal discovery, a retry must provide fresh outcomes even for known identities.
 $all=array_merge(array_map(fn($r)=>'steam:'.$r['appid'],$records),array_keys($excluded));sort($all,SORT_STRING);
 if($all!==$packages)throw new InvalidArgumentException('Incomplete Steam retry outcomes');
 $hash=hash('sha256',json_encode([$slot,$packages,$records,$details,$excluded,$at],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));$d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$cycle,$slot,$packages,$records,$details,$excluded,$at,$hash){
  pipeline_require_active($cycle,'steam');
  $q=$d->prepare("SELECT receipt FROM pipeline_discovery_retry_receipts WHERE cycle_id=? AND provider='steam' AND payload_hash=?");$q->execute([$cycle,$hash]);$saved=$q->fetchColumn();
  if($saved!==false)return json_decode($saved,true,512,JSON_THROW_ON_ERROR);
  $requested=count($packages);$current=pipeline_discovery_retry_due_packages($d,$cycle,'steam',$slot,$packages);
  if(!$current)return ['state'=>'superseded','processed'=>0];
  // A different collector may settle only part of this immutable batch. Apply
  // the still-due subset, never replay stale values for the superseded subset.
  $owned=array_fill_keys($current,true);$superseded=$requested-count($current);$packages=$current;
  $records=array_values(array_filter($records,fn($r)=>isset($owned['steam:'.$r['appid']])));
  $details=array_values(array_filter($details,fn($r)=>isset($owned['steam:'.$r['appid']])));
  $excluded=array_intersect_key($excluded,$owned);
  $result=pipeline_apply_steam_discovery_outcomes($cycle,$packages,$records,$details,$excluded,$at);
  $reply=['state'=>'committed','processed'=>$requested,'deferred_observations'=>$result['deferred_discovery_observations'],'result'=>$result];
  if($superseded)$reply+=['applied'=>count($current),'superseded'=>$superseded];
  $d->prepare("INSERT INTO pipeline_discovery_retry_receipts(cycle_id,provider,payload_hash,receipt) VALUES(?,'steam',?,?)")->execute([$cycle,$hash,json_encode($reply,JSON_THROW_ON_ERROR)]);return $reply;
 });
}
function pipeline_discovery_retry_submit(int $cycle,int $slot,array $packages,array $records,array $excluded,array $deferred):array {
 pipeline_validate_retry_slot($slot);pipeline_validate_discovery_deferred($deferred);
 // Also validate bounded identity syntax through the canonical discovery lookup.
 pipeline_discovery_known($packages);$ordered=$packages;sort($ordered,SORT_STRING);
 $all=array_merge(array_keys($records),array_keys($excluded),array_keys($deferred));sort($all,SORT_STRING);
 if($ordered!==$packages||$all!==$packages)throw new InvalidArgumentException('Incomplete discovery retry outcomes');
 foreach($excluded as $r)if(!is_array($r)||!in_array($r['evidence']??null,['play_rpc_not_found','play_non_game_category'],true))throw new InvalidArgumentException('Unverified retry exclusion');
 if($records){pipeline_validate_play_coverage($records,array_keys($records));foreach($records as $r)if(isset($r['availability']))throw new InvalidArgumentException('Retry discovery cannot remove saved games');}
 $hash=hash('sha256',json_encode([$slot,$packages,$records,$excluded,$deferred],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));$d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$cycle,$slot,$packages,$records,$excluded,$deferred,$hash){
  pipeline_require_active($cycle,'google_play');
  $q=$d->prepare("SELECT receipt FROM pipeline_discovery_retry_receipts WHERE cycle_id=? AND provider='google_play' AND payload_hash=?");$q->execute([$cycle,$hash]);$saved=$q->fetchColumn();
  if($saved!==false)return json_decode($saved,true,512,JSON_THROW_ON_ERROR);
  $requested=count($packages);$current=pipeline_discovery_retry_due_packages($d,$cycle,'google_play',$slot,$packages);
  if(!$current)return ['state'=>'superseded','processed'=>0];
  $owned=array_fill_keys($current,true);$superseded=$requested-count($current);
  $records=array_intersect_key($records,$owned);$excluded=array_intersect_key($excluded,$owned);$deferred=array_intersect_key($deferred,$owned);
  $result=$records?v2_apply_update_envelope(['schema'=>1,'kind'=>'google_play','details_mode'=>'worker_patch','records'=>$records]):[];
  pipeline_save_discovery_outcomes($d,$cycle,array_merge(array_keys($records),array_keys($excluded)),$deferred);
  $reply=['state'=>'committed','processed'=>$requested,'deferred_observations'=>count($deferred),'result'=>$result];
  if($superseded)$reply+=['applied'=>count($current),'superseded'=>$superseded];
  $d->prepare("INSERT INTO pipeline_discovery_retry_receipts(cycle_id,provider,payload_hash,receipt) VALUES(?,'google_play',?,?)")->execute([$cycle,$hash,json_encode($reply,JSON_THROW_ON_ERROR)]);
  return $reply;
 });
}
