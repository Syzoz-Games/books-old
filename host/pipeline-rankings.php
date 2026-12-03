<?php
declare(strict_types=1);require_once __DIR__.'/pipeline-discovery.php';
function pipeline_ranking_known(mixed $packages):array {
 if(!is_array($packages)||!array_is_list($packages)||!$packages||count($packages)>1000||count(array_unique($packages))!==count($packages))throw new InvalidArgumentException('Invalid ranked identities');foreach($packages as $p)if(!is_string($p)||!preg_match('/^steam:[1-9][0-9]{0,9}$/D',$p)||(int)substr($p,6)>4294967295)throw new InvalidArgumentException('Invalid ranked identity');$q=catalog_v2_db()->prepare("SELECT package FROM games WHERE platform='windows' AND package IN (".implode(',',array_fill(0,count($packages),'?')).')');$q->execute($packages);return $q->fetchAll(PDO::FETCH_COLUMN);
}
function pipeline_resolve_ranked_games(int $cycle,array $packages,array $records,array $details,array $excluded,int $at):array {
 pipeline_require_active($cycle,'steam');pipeline_validate_steam_outcomes($packages,$records,$details,$excluded,$at);
 $result=$records?v2_apply_update_envelope(['schema'=>1,'kind'=>'steam','checked_at'=>$at,'records'=>$records,'details'=>$details]):[];
 return ['state'=>'resolved','packages'=>$packages,'excluded'=>$excluded,'result'=>$result];
}
function pipeline_validate_ranking_audit(array $snapshot):void {
 $total=$snapshot['source_total']??null;$rows=$snapshot['source_app_rows']??null;$excluded=$snapshot['excluded']??null;$entries=$snapshot['entries']??null;
 if(!is_int($total)||$total<1||!is_int($rows)||$rows<1||$rows>$total||!is_array($excluded)||!array_is_list($excluded)||!is_array($entries)||!array_is_list($entries)||count($entries)+count($excluded)!==$rows)throw new InvalidArgumentException('Incomplete ranking audit');
 $positions=[];$packages=[];foreach(array_merge($entries,$excluded) as $r){$p=$r['package']??null;$n=$r['position']??null;if(!is_string($p)||!preg_match('/^steam:[1-9][0-9]*$/D',$p)||!is_int($n)||$n<1||$n>$total||isset($positions[$n])||isset($packages[$p]))throw new InvalidArgumentException('Invalid ranking source position');$positions[$n]=true;$packages[$p]=true;}
 foreach($excluded as $r)if(!pipeline_valid_steam_exclusion($r['package'],$r))throw new InvalidArgumentException('Unverified ranking exclusion');
}
function pipeline_publish_ranking(int $cycle,array $snapshot):array {
 pipeline_validate_ranking_audit($snapshot);
 $list=$snapshot['list']??null;if(!in_array($list,['popularwishlistfile','popularnewrelisesfile','popularetopsellerfile'],true))throw new InvalidArgumentException('Invalid ranking list');
 $hash=hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));$d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$cycle,$snapshot,$list,$hash){
  $d->query('SELECT id FROM pipeline_control WHERE id=1 FOR UPDATE')->fetchColumn();pipeline_require_active($cycle,'steam');
  $q=$d->prepare('SELECT payload_hash,receipt FROM pipeline_ranking_receipts WHERE cycle_id=? AND list=?');$q->execute([$cycle,$list]);$saved=$q->fetch();
  if($saved){if(!hash_equals($saved['payload_hash'],$hash))throw new InvalidArgumentException('Conflicting ranking publication');return json_decode($saved['receipt'],true,512,JSON_THROW_ON_ERROR);}
  $result=v2_apply_update_envelope(['schema'=>1,'kind'=>'rankings','snapshots'=>[$snapshot]]);
  if(($result[$list]??null)==='stale')throw new InvalidArgumentException('Ranking snapshot is older than the saved list');
  $excludedCounts=[];foreach($snapshot['excluded'] as $excluded){$key=$excluded['evidence'];$excludedCounts[$key]=($excludedCounts[$key]??0)+1;}$receipt=['state'=>'published','list'=>$list,'source_total'=>$snapshot['source_total'],'source_app_rows'=>$snapshot['source_app_rows'],'excluded_counts'=>$excludedCounts,'result'=>$result];$d->prepare('INSERT INTO pipeline_ranking_receipts(cycle_id,list,payload_hash,receipt) VALUES(?,?,?,?)')->execute([$cycle,$list,$hash,json_encode($receipt,JSON_THROW_ON_ERROR)]);
  $q=$d->prepare('SELECT COUNT(*) FROM pipeline_ranking_receipts WHERE cycle_id=?');$q->execute([$cycle]);if((int)$q->fetchColumn()===3)$d->prepare("UPDATE pipeline_stages SET rankings_done=1 WHERE cycle_id=? AND provider='steam'")->execute([$cycle]);return $receipt;
 });
}
