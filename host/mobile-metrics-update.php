<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';require_once __DIR__.'/transactions.php';
/** Provider patches preserve absent fields. Each independent measurement has its own clock. */
function v2_update_play_metrics(int $gameId,array $patch):array {
 $at=$patch['checked_at']??null;if(!is_int($at)||$at<1||$at>time()+300)throw new InvalidArgumentException('Invalid observation timestamp');
 foreach(['install_count','rating_count','release_ts'] as $field)if(array_key_exists($field,$patch)&&$patch[$field]!==null&&(!is_int($patch[$field])||$patch[$field]<0||$patch[$field]>9007199254740991))throw new InvalidArgumentException('Invalid '.$field);
 if(isset($patch['release_source'])&&(!in_array($patch['release_source'],['appstorespy','google_play'],true)||!isset($patch['release_ts'])))throw new InvalidArgumentException('Invalid release source');
 if(array_key_exists('rating',$patch)&&$patch['rating']!==null&&(!is_int($patch['rating'])&&!is_float($patch['rating'])||!is_finite((float)$patch['rating'])||$patch['rating']<0||$patch['rating']>5))throw new InvalidArgumentException('Invalid rating');
 if(array_key_exists('rating',$patch)&&$patch['rating']!==null&&(float)$patch['rating']===0.0)$patch['rating']=null;
 if(($patch['rating_count']??null)===0&&isset($patch['rating'])&&$patch['rating']>0)throw new InvalidArgumentException('Zero ratings cannot have a positive score');
 if(isset($patch['availability'])&&!in_array($patch['availability'],['live','removed','unknown'],true))throw new InvalidArgumentException('Invalid availability');
 // Removal is an availability observation, not a new measurement of zero or no rating.
 if(($patch['availability']??null)==='removed')foreach(['install_count','rating','rating_count','release_ts'] as $field)unset($patch[$field]);
 $installAt=$patch['install_checked_at']??$at;if(!is_int($installAt)||$installAt<1||$installAt>time()+300)throw new InvalidArgumentException('Invalid install time');
 $scope=$patch['rating_scope']??'US';if(!is_string($scope)||!preg_match('/^[A-Z]{2}$/D',$scope))throw new InvalidArgumentException('Invalid rating storefront');
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$gameId,$patch,$at,$scope,$installAt){
  $q=$d->prepare('SELECT * FROM games WHERE id=? FOR UPDATE');$q->execute([$gameId]);$game=$q->fetch();if(!$game||$game['platform']!=='mobile')throw new InvalidArgumentException('Unknown mobile game');
  $q=$d->prepare('SELECT * FROM game_metrics WHERE game_id=?');$q->execute([$gameId]);$metrics=$q->fetch();if(!$metrics)throw new RuntimeException('Missing metrics row');
  // A score and count from different storefronts must never be combined.
  if($scope!==($metrics['rating_scope']??'US')){
   $paired=($patch['rating_count']??null)===0||(isset($patch['rating_count'])&&isset($patch['rating']));
   if(!$paired||$at<=max((int)($metrics['rating_checked_at']??0),(int)($metrics['rating_count_checked_at']??0))){unset($patch['rating'],$patch['rating_count']);}
  }
  $applied=[];$skipped=[];$metricValues=[];$gameValues=[];$zeroRating=($patch['rating_count']??null)===0;
  foreach(['install_count'=>['installs','installs_checked_at'],'rating_count'=>['rating_count','rating_count_checked_at']] as $input=>[$column,$clock]){
   if($input==='rating_count'&&$zeroRating)continue;
   if(!array_key_exists($input,$patch))continue;if($patch[$input]===null){$skipped[]=$input;continue;}
   $fieldAt=$input==='install_count'?$installAt:$at;if($fieldAt<=(int)($metrics[$clock]??0)){$skipped[]=$input;continue;}
   $metricValues[$column]=$patch[$input];$metricValues[$clock]=$fieldAt;
   if($input==='install_count')$metricValues+=['installs_source'=>'google_play','installs_estimated'=>0,'installs_max'=>null];
   $applied[]=$input;
  }
  if($zeroRating){
   if($at<=max((int)($metrics['rating_checked_at']??0),(int)($metrics['rating_count_checked_at']??0)))$skipped[]='rating_count';
   else{$metricValues+=['rating'=>null,'rating_count'=>0,'rating_source'=>'google_play','rating_scope'=>$scope,'rating_markets'=>null,'rating_checked_at'=>$at,'rating_count_checked_at'=>$at];array_push($applied,'rating','rating_count');}
  }
  elseif(array_key_exists('rating',$patch)&&$patch['rating']!==null){
   if($at<=(int)($metrics['rating_checked_at']??0))$skipped[]='rating';
   else{$metricValues+=['rating'=>$patch['rating'],'rating_source'=>'google_play','rating_scope'=>$scope,'rating_markets'=>null,'rating_checked_at'=>$at];$applied[]='rating';}
  }
  if(array_key_exists('release_ts',$patch)&&$patch['release_ts']!==null){
   $q=$d->prepare('SELECT source FROM play_release_sources WHERE game_id=?');$q->execute([$gameId]);$savedSource=$q->fetchColumn();
   if($at<=(int)($game['store_release_checked_at']??0)||($savedSource==='appstorespy'&&($patch['release_source']??'google_play')!=='appstorespy'))$skipped[]='release_ts';
   else{
    // AppStoreSpy is the preferred source. A missing/failed optional lookup or
    // on-demand Play refresh must not replace its last successful observation.
    // Among Google Play storefront observations, retain the earliest date.
    $releaseSource=$patch['release_source']??'google_play';
    $release=$patch['release_ts'];$saved=$game['store_release_ts']??($game['release_basis']==='store'?$game['release_ts']:null);
    if($releaseSource==='google_play'&&$saved!==null&&(int)$saved>0)$release=min($release,(int)$saved);
    $gameValues+=['store_release_ts'=>$release,'store_release_checked_at'=>$at,'release_ts'=>$release,'release_basis'=>'store'];$applied[]='release_ts';
    if($releaseSource==='appstorespy')$d->prepare('INSERT INTO play_release_sources(game_id,source) VALUES(?,?) ON DUPLICATE KEY UPDATE source=VALUES(source)')->execute([$gameId,$releaseSource]);
   }
  }
  if(isset($patch['availability'])){
   if($at<=(int)($game['availability_checked_at']??0))$skipped[]='availability';
   else{$gameValues+=['availability'=>$patch['availability'],'availability_checked_at'=>$at,'availability_source'=>'google_play'];$applied[]='availability';}
  }
  // Resolve every independent observation clock before writing, then update
  // each row once. Missing/stale fields never enter these assignment maps.
  if($gameValues){
   $set=implode(',',array_map(static fn($column)=>$column.'=?',array_keys($gameValues)));
   $d->prepare('UPDATE games SET '.$set.' WHERE id=?')->execute([...array_values($gameValues),$gameId]);
  }
  if($applied){
   $set=implode('',array_map(static fn($column)=>$column.'=?,',array_keys($metricValues)));
   $d->prepare('UPDATE game_metrics SET '.$set.'metrics_checked_at=GREATEST(COALESCE(metrics_checked_at,0),?) WHERE game_id=?')->execute([...array_values($metricValues),$at,$gameId]);
  }
  return ['applied'=>$applied,'skipped'=>$skipped];
 });
}
