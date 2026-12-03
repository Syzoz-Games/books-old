<?php
require_once __DIR__.'/bootstrap.php';require_once dirname(__DIR__).'/apkpure-explorer/country-ratings.php';
require_once __DIR__.'/transactions.php';require_once __DIR__.'/market-rating-projection.php';
function v2_market_ratings(int $id,string $package):?array{
 return v2_atomic(catalog_v2_db(),fn()=>v2_market_ratings_snapshot($id,$package));
}
function v2_market_ratings_snapshot(int $id,string $package):?array{
 $d=catalog_v2_db();$q=$d->prepare('SELECT checked_at FROM market_rating_state WHERE game_id=?');$q->execute([$id]);$at=$q->fetchColumn();if($at===false)return null;
 $q=$d->prepare('SELECT r.market_code code,m.name,r.rating,r.status,r.checked_at FROM game_market_ratings r JOIN rating_markets m ON m.code=r.market_code WHERE r.game_id=? ORDER BY r.position');$q->execute([$id]);$rows=$q->fetchAll();$q=$d->prepare('SELECT rating,rating_count,rating_source,rating_scope,rating_checked_at FROM game_metrics WHERE game_id=?');$q->execute([$id]);$rows=v2_market_effective_us($rows,$q->fetch()?:[]);$stale=false;foreach($rows as &$r){$r['rating']=$r['rating']===null?null:(float)$r['rating'];$r['checked_at']=$r['checked_at']===null?null:(int)$r['checked_at'];$r['stale']=$r['checked_at']===null||$r['checked_at']<(int)$at;$stale=$stale||$r['stale'];}unset($r);return rating_summary($package,$rows,(int)$at)+['stale'=>$stale];
}
