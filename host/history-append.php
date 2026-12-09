<?php
declare(strict_types=1);
require_once __DIR__.'/history-write.php';
/** Add verified observations without replacing days or advancing the import revision.
 * Used by on-demand reads and recovery; old points must remain independently replayable.
 */
function v2_history_append_observations(array $games,?int $now=null):array {
 $now??=time();$batch=history_validate(['schema'=>1,'mode'=>'merge','games'=>$games],$now);$d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$batch,$now){
  $packages=array_column($batch['games'],'package');
  $q=$d->prepare('SELECT id,package FROM games WHERE platform=\'mobile\' AND package IN ('.implode(',',array_fill(0,count($packages),'?')).') ORDER BY id FOR UPDATE');$q->execute($packages);$map=$q->fetchAll(PDO::FETCH_KEY_PAIR);$ids=array_flip($map);
  if(count($ids)!==count($packages))throw new InvalidArgumentException('History recovery requires existing mobile identities');
  $before=v2_trends_growth_fingerprint(array_keys($map));$saved=0;$skipped=0;
  $read=$d->prepare('SELECT total_installs,period FROM install_samples WHERE game_id=? AND observed_at=?');
  $put=$d->prepare('INSERT INTO install_samples(game_id,observed_at,total_installs,period) VALUES(?,?,?,?)');
  foreach($batch['games'] as $game){$id=(int)$ids[$game['package']];$changed=false;
   foreach($game['points'] as $point){$read->execute([$id,$point['observed_at']]);$old=$read->fetch();
    if($old){if((int)$old['total_installs']!==$point['total_installs']||(int)$old['period']!==$point['period'])throw new DomainException('Conflicting observation at the same timestamp');$skipped++;continue;}
    $put->execute([$id,$point['observed_at'],$point['total_installs'],$point['period']]);$saved++;$changed=true;
   }
   if(!$changed)continue;
   // Revision zero cannot supersede any real collector import. Existing revisions/hashes stay intact.
   $d->prepare('INSERT INTO install_history_state(game_id,revision,payload_hash,uploaded_at) VALUES(?,0,UNHEX(?),?) ON DUPLICATE KEY UPDATE uploaded_at=VALUES(uploaded_at)')->execute([$id,hash('sha256','append-only history'),$now]);
   $q=$d->prepare('SELECT MIN(observed_at) FROM install_samples WHERE game_id=?');$q->execute([$id]);v2_save_chart_first_observed($d,$id,(int)$q->fetchColumn());v2_history_growth($id,$now);
  }
  if($saved&&$before!==v2_trends_growth_fingerprint(array_keys($map)))v2_advance_trends_growth();
  return ['saved_observations'=>$saved,'existing_observations'=>$skipped];
 });
}
