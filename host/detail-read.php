<?php
declare(strict_types=1);
require_once __DIR__.'/mobile-read.php';require_once __DIR__.'/store-read.php';require_once __DIR__.'/history-read.php';
require_once __DIR__.'/transactions.php';
function v2_detail(string $package,bool $versionsOnly=false):array{
 return v2_atomic(catalog_v2_db(),fn()=>v2_detail_snapshot($package,$versionsOnly));
}
function v2_detail_snapshot(string $package,bool $versionsOnly=false):array{
 if(strlen($package)>250||!preg_match('/^(?:steam:[1-9][0-9]{0,9}|[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+)$/D',$package))throw new InvalidArgumentException('Invalid package');
 $d=catalog_v2_db();$q=$d->prepare('SELECT * FROM catalog_games WHERE package=?');$q->execute([$package]);$out=$q->fetch();if(!$out)throw new InvalidArgumentException('Unknown game');$id=(int)$out['id'];
 if(!$versionsOnly)$out['iap_range']=v2_iap_range_read($id);
 if($out['platform']==='windows'){
  require_once __DIR__.'/review-history.php';$out['review_history']=v2_review_history_read($package,$id);$out['steam']=v2_steam_detail($id);$out['install_history']=$out['installs']===null&&$out['installs_source']==='steamspy'?['package'=>$package,'points'=>[],'unavailable'=>true]:v2_history_read($package,$id);
  $out['install_history']['estimated']=($out['installs_source']??null)==='steamspy';$out['install_history']['source']=$out['installs_source']??'uploaded';return $out;
 }
 $q=$d->prepare('SELECT listing_only FROM play_details WHERE game_id=?');$q->execute([$id]);$listingOnly=(bool)$q->fetchColumn();$parts=$versionsOnly?['version_history']:['apk','version_history','play'];
 if($listingOnly){$out['listing_source']='google_play';$out['version_history']=['versions'=>[],'scope'=>'Google Play listing'];if(!$versionsOnly){$out['play']=v2_play_read($id,$package);if(time()-(int)($out['play']['checked_at']??0)>=900&&$out['availability']!=='removed')$out['_refresh_parts']=['play'];}}
 else{
  // Reuse the existing provider TTLs; no upstream calls or legacy data reads here.
  if(!defined('DATA_DIR'))define('DATA_DIR',dirname(__DIR__).'/apkpure-catalog');
  require_once dirname(__DIR__).'/apkpure-explorer/detail-data.php';$specs=detail_specs($package);$refresh=[];
  foreach($parts as $part){$a=match($part){'apk'=>v2_apk_read($id),'version_history'=>v2_version_read($id),'play'=>v2_play_read($id,$package)};$fresh=$a!==null&&time()-(int)($a['checked_at']??0)<$specs[$part]['ttl'];
   $blocked=$part==='play'&&$out['availability']==='removed'&&(int)$out['availability_checked_at']>=time()-86400;
   if($a!==null)$out[$part]=$a+['cached'=>true,'stale'=>!$fresh];elseif($blocked)$out[$part.'_error']='Google Play listing not found in the US. Showing saved catalog information.';
   if(!$fresh&&!$blocked)$refresh[]=$part;
  }if($refresh)$out['_refresh_parts']=$refresh;
 }
 $out['first_seen']=$out['first_seen_at']===null?null:str_replace(' ','T',$out['first_seen_at']).'Z';
 if(!$versionsOnly)$out['install_history']=v2_history_read($package,$id);return $out;
}
