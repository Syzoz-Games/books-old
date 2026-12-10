<?php
declare(strict_types=1);
require_once __DIR__.'/browse.php';
function v2_hydrate_cards(array $ids):array {
 if(!$ids)return [];
 $rows=v2_query('SELECT * FROM catalog_cards WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids)->fetchAll();$by=array_column($rows,null,'id');return array_values(array_filter(array_map(fn($id)=>$by[$id]??null,$ids)));
}
require_once __DIR__.'/group-snapshot.php';
function v2_niche_results(array $params,string $group='',int $page=1,string $search=''):array {
 if(strlen($group)>250||strlen($search)>200||!preg_match('//u',$search)||$page<1||$page>1000000)throw new InvalidArgumentException('Invalid group request');
 if(!(int)v2_query("SELECT ready FROM catalog_index_state WHERE name='niches'")->fetchColumn())throw new RuntimeException('Niche index unavailable');
 return v2_games($params,function(PDO $d,string $base,string $countBase,array $args,string $order,?array $collection)use($group,$page,$search,$params){
  if($group!==''&&$search!==''){
   if(preg_match('/^[a-f0-9]{20}$/D',$group)){$predicate='g.id IN (SELECT nm.game_id FROM niche_members nm JOIN niche_families nf ON nf.id=nm.family_id WHERE nf.source_id=UNHEX(?))';$values=[$group];}
   elseif(str_starts_with($group,'single:')){$predicate='g.package=? AND NOT EXISTS(SELECT 1 FROM niche_members nm WHERE nm.game_id=g.id)';$values=[substr($group,7)];}
   else throw new InvalidArgumentException('Invalid family');
   if($search!==''){$pattern=v2_literal_search($search);$predicate.=' AND (g.title REGEXP BINARY ? OR g.developer REGEXP BINARY ? OR g.package REGEXP BINARY ?)';array_push($values,$pattern,$pattern,$pattern);}
   $add=fn($sql)=>$sql.(str_contains($sql,' WHERE ')?' AND ':' WHERE ').$predicate;
   $a=[...$args,...$values];$total=(int)v2_query('SELECT COUNT(*)'.$add($countBase),$a)->fetchColumn();$pages=max(1,(int)ceil($total/100));$page=min($page,$pages);
   $ids=v2_query('SELECT g.id'.$add($base).' ORDER BY '.$order.' LIMIT 100 OFFSET '.(($page-1)*100),$a)->fetchAll(PDO::FETCH_COLUMN);
   return ['games'=>v2_hydrate_cards($ids),'total'=>$total,'page'=>$page,'pages'=>$pages];
  }
  $handle=v2_group_snapshot_open('niche',$params);
  if(!isset($handle['build']))return v2_group_snapshot_page($handle,$group,$page);
  try{
  $d->exec('DROP TEMPORARY TABLE IF EXISTS niche_selected');
  $d->exec('CREATE TEMPORARY TABLE niche_selected(position INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,game_id INT UNSIGNED NOT NULL,family_key BIGINT NOT NULL,platform ENUM("mobile","windows") NOT NULL,category VARCHAR(255),KEY family_position(family_key,position)) ENGINE=InnoDB');
  // Filters and ordering are exactly the same SQL selection used by ordinary cards.
  $whereAt=strpos($base,' WHERE ');$membership=' LEFT JOIN niche_members nm ON nm.game_id=g.id';
  $joined=$whereAt===false?$base.$membership:substr($base,0,$whereAt).$membership.substr($base,$whereAt);
  v2_query('INSERT INTO niche_selected(game_id,family_key,platform,category) SELECT g.id,COALESCE(nm.family_id,-CAST(g.id AS SIGNED)),g.platform,g.category'.$joined.' ORDER BY '.$order,$args);
  $games=(int)$d->query('SELECT COUNT(*) FROM niche_selected')->fetchColumn();
  $snapshot=v2_niche_snapshot_publish($handle,$games);
  }finally{fclose($handle['lock']);$d->exec('DROP TEMPORARY TABLE IF EXISTS niche_selected');$d->exec('DROP TEMPORARY TABLE IF EXISTS niche_selected_groups');}
  return v2_group_snapshot_page($snapshot,$group,$page);
 });
}
