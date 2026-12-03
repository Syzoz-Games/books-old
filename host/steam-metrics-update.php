<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/transactions.php';require_once __DIR__.'/steam-rating-fields.php';require_once __DIR__.'/review-history.php';
require_once dirname(__DIR__).'/steam-explorer/app.php';
/** Uses the existing collector envelope and validators; writes only canonical metrics. */
function v2_update_steam_metrics(int $gameId,array $patch):array {
 $installs=steam_install_fields($patch);$rating=v2_steam_rating_fields($patch);
 $db=catalog_v2_db();return v2_atomic($db,function()use($db,$gameId,$installs,$rating){
  $q=$db->prepare('SELECT platform FROM games WHERE id=? FOR UPDATE');$q->execute([$gameId]);
  if($q->fetchColumn()!=='windows')throw new InvalidArgumentException('Unknown Steam game');
  $q=$db->prepare('SELECT * FROM game_metrics WHERE game_id=?');$q->execute([$gameId]);$saved=$q->fetch();
  if(!$saved)throw new RuntimeException('Missing metrics row');
  $applied=[];$skipped=[];
  if($installs!==null){
   [$min,$max,$source,$at]=$installs;
   if($at<=(int)($saved['installs_checked_at']??0))$skipped[]='installs';
   else{$db->prepare('UPDATE game_metrics SET installs=?,installs_max=?,installs_source=?,installs_checked_at=?,installs_estimated=1,metrics_checked_at=GREATEST(COALESCE(metrics_checked_at,0),?) WHERE game_id=?')->execute([$min,$max,$source,$at,$at,$gameId]);$applied[]='installs';}
  }
  if($rating!==null){
   [$score,$count,$source,$at]=$rating;
   // A Steam review summary is one observation: its score and count must stay paired.
   if($at<=max((int)($saved['rating_checked_at']??0),(int)($saved['rating_count_checked_at']??0)))$skipped[]='rating';
   else{$db->prepare("UPDATE game_metrics SET rating=?,rating_count=?,rating_source=?,rating_scope='global',rating_markets=NULL,rating_checked_at=?,rating_count_checked_at=?,metrics_checked_at=GREATEST(COALESCE(metrics_checked_at,0),?) WHERE game_id=?")->execute([$score,$count,$source,$at,$at,$at,$gameId]);$applied[]='rating';}
  }
  $historySaved=$rating!==null?v2_save_review_sample($gameId,$rating[1],$rating[3],$rating[2]):false;
  $suppressed=v2_reconcile_steam_estimate($db,$gameId);
  return ['applied'=>$applied,'skipped'=>$skipped,'estimate_suppressed'=>$suppressed,'review_history_saved'=>$historySaved];
 });
}

/** Run under the same parent game lock after metrics or release-status changes. */
function v2_reconcile_steam_estimate(PDO $db,int $gameId):bool {
 if(!$db->inTransaction())throw new LogicException('Estimate reconciliation requires a transaction');
 $q=$db->prepare("UPDATE game_metrics m JOIN games g ON g.id=m.game_id SET m.installs=NULL,m.installs_max=NULL WHERE g.id=? AND g.platform='windows' AND (m.installs IS NOT NULL OR m.installs_max IS NOT NULL) AND (g.is_upcoming=1 OR (m.installs_source='steamspy' AND m.rating_source='steam_store_summary' AND m.rating_count>m.installs_max))");
 $q->execute([$gameId]);return $q->rowCount()>0;
}
