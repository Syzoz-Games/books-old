<?php
declare(strict_types=1);
require_once __DIR__.'/play-release-search.php';
/** Capture before sample replacement: the earliest observation is durable provenance. */
function v2_chart_first_observed(PDO $db,int $id,?int $incoming=null):?int {
 $q=$db->prepare('SELECT first_observed_at FROM install_history_state WHERE game_id=?');$q->execute([$id]);$saved=$q->fetchColumn();
 $q=$db->prepare('SELECT observed_at FROM install_samples WHERE game_id=? ORDER BY observed_at LIMIT 1');$q->execute([$id]);$sample=$q->fetchColumn();
 $times=array_filter([$saved,$sample,$incoming],static fn($v)=>$v!==false&&$v!==null&&(int)$v>0);return $times?min(array_map('intval',$times)):null;
}
function v2_save_chart_first_observed(PDO $db,int $id,?int $at):void {
 if($at===null)return;
 $db->prepare('UPDATE install_history_state SET first_observed_at=CASE WHEN first_observed_at IS NULL OR first_observed_at>? THEN ? ELSE first_observed_at END WHERE game_id=?')->execute([$at,$at,$id]);
}
/** Materialize once on writes; indexed list/filter queries continue using games.release_ts. */
function v2_resolve_play_release(PDO $db,int $id,?int $update=null):bool {
 if(!$db->inTransaction())throw new LogicException('Release resolution requires a transaction');
 $q=$db->prepare('SELECT g.platform,g.availability,g.store_release_ts,g.release_ts,g.release_basis,h.first_observed_at FROM games g LEFT JOIN install_history_state h ON h.game_id=g.id WHERE g.id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
 if(!$row||$row['platform']!=='mobile'||$row['availability']!=='live')return false;
 if($row['first_observed_at']===null){$row['first_observed_at']=v2_chart_first_observed($db,$id);v2_save_chart_first_observed($db,$id,$row['first_observed_at']);}
 if($row['store_release_ts']!==null){$date=(int)$row['store_release_ts'];$basis='store';}
 elseif($row['release_basis']==='store'&&(int)$row['release_ts']>0){$date=(int)$row['release_ts'];$basis='store';}
 elseif(play_release_search_pending($db,$id)){$date=null;$basis='unknown';}
 elseif($row['first_observed_at']!==null){$date=(int)$row['first_observed_at'];$basis='recorded';}
 else {
  if($update===null){$q=$db->prepare('SELECT updated_date FROM game_details WHERE game_id=? AND updated_source=?');$q->execute([$id,'google_play']);$label=$q->fetchColumn();$update=is_string($label)?strtotime($label):false;}
  if(!$update||$update<1||$update>time()+300){if($row['release_basis']!=='recorded')return false;$date=null;$basis='unknown';}
  else{$date=(int)$update;$basis='update';}
 }
 if((int)($row['release_ts']??0)===$date&&$row['release_basis']===$basis)return false;
 $db->prepare('UPDATE games SET release_ts=?,release_basis=? WHERE id=?')->execute([$date,$basis,$id]);return true;
}
