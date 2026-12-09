<?php
declare(strict_types=1);
require_once __DIR__.'/mobile-write.php';require_once __DIR__.'/mobile-metrics-update.php';
require_once __DIR__.'/history-append.php';
/** One transaction is the public write boundary for a successfully parsed Play observation. */
function v2_apply_play_observation(string $package,array $record):array {
 if(!preg_match('/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/D',$package)||strlen($package)>250||($record['package']??null)!==$package)throw new InvalidArgumentException('Observation package mismatch');
 foreach(['description','release_date','category','install_display','publisher_url','source','video'] as $field)if(isset($record[$field])&&(!is_string($record[$field])||strlen($record[$field])>($field==='description'?2000000:8192)))throw new InvalidArgumentException('Invalid '.$field);
 $screens=$record['screenshots']??[];if(!is_array($screens)||!array_is_list($screens)||count($screens)>256)throw new InvalidArgumentException('Invalid screenshots');foreach($screens as $url)if(!is_string($url)||strlen($url)>8192||parse_url($url,PHP_URL_SCHEME)!=='https'||!filter_var($url,FILTER_VALIDATE_URL))throw new InvalidArgumentException('Invalid screenshot URL');
 foreach(['checked_at','description','screenshots','install_count','release_date','release_ts','category','publisher_url','source'] as $field)if(!array_key_exists($field,$record))throw new InvalidArgumentException('Incomplete detail observation; use the metric patch writer for partial updates');
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$package,$record){
  $q=$d->prepare('SELECT g.id,x.description,x.url FROM games g JOIN game_details x ON x.game_id=g.id WHERE g.package=?');$q->execute([$package]);$g=$q->fetch();if(!$g)throw new InvalidArgumentException('Discover the game before applying metrics');
  $patch=array_intersect_key($record,array_flip(['checked_at','install_count','rating','rating_count','release_ts']));$patch['availability']='live';$result=v2_update_play_metrics((int)$g['id'],$patch);
  $result['details_saved']=v2_save_play((int)$g['id'],$record,$g['description'],str_starts_with($g['url']??'','https://play.google.com/'));
  if(is_int($record['install_count']??null))$result['history']=v2_history_append_observations([['package'=>$package,'revision'=>$record['checked_at'],'points'=>[['observed_at'=>$record['checked_at'],'total_installs'=>$record['install_count'],'period'=>1]]]]);
  return $result;
 });
}
