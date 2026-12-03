<?php
declare(strict_types=1);require_once __DIR__.'/steam-metrics-update.php';
/** Release status has its own clock; general metadata must not overwrite it. */
function v2_update_steam_release(int $gameId,array $observation):bool {
 $at=$observation['checked_at']??null;$upcoming=$observation['coming_soon']??null;
 if(!is_int($at)||$at<1||$at>time()+300||!is_bool($upcoming))throw new InvalidArgumentException('Invalid release observation');
 $hasRelease=array_key_exists('release_ts',$observation);$release=$observation['release_ts']??null;if($release!==null&&(!is_int($release)||$release<1||$release>4294967295))throw new InvalidArgumentException('Invalid release timestamp');
 $db=catalog_v2_db();return v2_atomic($db,function()use($db,$gameId,$at,$upcoming,$release,$hasRelease){
  $q=$db->prepare('SELECT platform,store_release_checked_at FROM games WHERE id=? FOR UPDATE');$q->execute([$gameId]);$g=$q->fetch();if(!$g||$g['platform']!=='windows')throw new InvalidArgumentException('Unknown Steam game');
  if($at<=(int)($g['store_release_checked_at']??0))return false;
  if($hasRelease){$db->prepare('UPDATE games SET store_release_ts=?,release_ts=?,release_basis=?,is_upcoming=?,store_release_checked_at=? WHERE id=?')->execute([$release,$release,$release===null?'unknown':'store',(int)$upcoming,$at,$gameId]);
  $db->prepare('UPDATE game_details SET create_date=? WHERE game_id=?')->execute([$release===null?null:gmdate('Y-m-d\TH:i:s\Z',$release),$gameId]);}
  else{$db->prepare('UPDATE games SET is_upcoming=?,store_release_checked_at=? WHERE id=?')->execute([(int)$upcoming,$at,$gameId]);}
  v2_reconcile_steam_estimate($db,$gameId);return true;
 });
}
