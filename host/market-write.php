<?php
declare(strict_types=1);require_once __DIR__.'/market-row-write.php';require_once __DIR__.'/generation.php';
function v2_save_market_observation(string $package,array $input):array {
 if(strlen($package)>250||!preg_match('/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/D',$package))throw new InvalidArgumentException('Invalid package');$at=$input['checked_at']??null;$rows=$input['markets']??null;$markets=rating_markets();
 if(!is_int($at)||$at<1||$at>time()+300||!is_array($rows)||!array_is_list($rows)||count($rows)!==count($markets))throw new InvalidArgumentException('Incomplete market observation');
 $rows=array_map(fn($row)=>is_array($row)?array_merge(array_intersect_key($row,array_flip(['code','rating','status'])),['checked_at'=>$at]):$row,$rows);v2_validate_market_rows($rows);
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$package,$at,$rows){$q=$d->prepare("SELECT id FROM games WHERE package=? AND platform='mobile' FOR UPDATE");$q->execute([$package]);$id=$q->fetchColumn();if($id===false)throw new InvalidArgumentException('Unknown game');$id=(int)$id;$q=$d->prepare('SELECT checked_at FROM market_rating_state WHERE game_id=?');$q->execute([$id]);$old=$q->fetchColumn();if($old!==false&&(int)$old>=$at)return ['applied'=>false];
  v2_apply_market_rows($d,$id,$rows);
  $d->prepare('INSERT INTO market_rating_state(game_id,checked_at) VALUES(?,?) ON DUPLICATE KEY UPDATE checked_at=VALUES(checked_at)')->execute([$id,$at]);v2_advance_catalog_generation();return ['applied'=>true];
 });
}
