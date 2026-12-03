<?php
declare(strict_types=1);
require_once __DIR__.'/steam-detail-write.php';require_once __DIR__.'/history-write.php';
/** Atomic enrichment boundary for known games; discovery owns creation/core metadata. */
function v2_apply_steam_updates(array $rows,array $details=[],?array $history=null):array {
 if(!array_is_list($rows)||count($rows)<1||count($rows)>5000)throw new InvalidArgumentException('Invalid Steam update batch');
 $byPackage=[];foreach($rows as $row){if(!is_array($row)||!is_int($row['appid']??null)||$row['appid']<1||$row['appid']>4294967295)throw new InvalidArgumentException('Invalid AppID');$package='steam:'.$row['appid'];if(isset($byPackage[$package]))throw new InvalidArgumentException('Duplicate AppID');v2_steam_rating_fields($row);steam_install_fields($row);$byPackage[$package]=$row;}
 steam_detail_documents($details,$rows);
 if($history!==null){$validated=history_validate($history,time());foreach($validated['games'] as $game){$row=$byPackage[$game['package']]??null;if(!$row)throw new InvalidArgumentException('History belongs to another batch');$estimate=steam_install_fields($row);$point=$game['points'][0]??null;if($estimate===null||count($game['points'])!==1||$game['revision']!==$estimate[3]||$point['observed_at']!==$estimate[3]||$point['total_installs']!==$estimate[0]||$point['period']!==1)throw new InvalidArgumentException('History does not match the owner estimate');}}
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$byPackage,$details,$history){
  $packages=array_keys($byPackage);$q=$d->prepare("SELECT id,package FROM games WHERE platform='windows' AND package IN (".implode(',',array_fill(0,count($packages),'?')).') ORDER BY id FOR UPDATE');$q->execute($packages);$games=$q->fetchAll();if(count($games)!==count($packages))throw new InvalidArgumentException('Discover every Steam game before applying updates');
  $out=['games'=>count($games),'metrics_applied'=>0,'metrics_skipped'=>0,'details_saved'=>0,'details_skipped'=>0];
  foreach($games as $game){$result=v2_update_steam_metrics((int)$game['id'],$byPackage[$game['package']]);$out['metrics_applied']+=count($result['applied']);$out['metrics_skipped']+=count($result['skipped']);}
  foreach($details as $detail)$out[v2_save_steam_detail($detail)?'details_saved':'details_skipped']++;
  if($history!==null)$out['history']=v2_history_receive($history);
  return $out;
 });
}
