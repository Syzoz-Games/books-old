<?php
declare(strict_types=1);
require_once __DIR__.'/niche-read.php';
// Uses the same filtered, ordered selection as niche grouping; no catalog writes.
require_once __DIR__.'/group-snapshot.php';
function v2_category_results(array $params,string $group='',int $page=1,string $search=''):array {
 if(strlen($group)>1100||strlen($search)>200||!preg_match('//u',$search)||$page<1||$page>1000000)throw new InvalidArgumentException('Invalid category request');
 return v2_games($params,function(PDO $d,string $base,string $countBase,array $args,string $order,?array $collection)use($group,$page,$search,$params){
  $category="LOWER(TRIM(COALESCE(g.category,'')))";
  if($group!==''&&$search!==''){
   if(!preg_match('/^category:([a-f0-9]*)$/D',$group,$match)||strlen($match[1])%2)throw new InvalidArgumentException('Invalid category');
   $key=hex2bin($match[1]);if(!preg_match('//u',$key))throw new InvalidArgumentException('Invalid category');
   $predicate=$category.'=?';$values=[$key];
   if($search!==''){$pattern=v2_literal_search($search);$predicate.=' AND (g.title REGEXP BINARY ? OR g.developer REGEXP BINARY ? OR g.package REGEXP BINARY ?)';array_push($values,$pattern,$pattern,$pattern);}
   $add=fn($sql)=>$sql.(str_contains($sql,' WHERE ')?' AND ':' WHERE ').$predicate;
   $a=[...$args,...$values];$total=(int)v2_query('SELECT COUNT(*)'.$add($countBase),$a)->fetchColumn();$pages=max(1,(int)ceil($total/100));$page=min($page,$pages);
   $ids=v2_query('SELECT g.id'.$add($base).' ORDER BY '.$order.' LIMIT 100 OFFSET '.(($page-1)*100),$a)->fetchAll(PDO::FETCH_COLUMN);
   return ['games'=>v2_hydrate_cards($ids),'total'=>$total,'page'=>$page,'pages'=>$pages];
  }
  $handle=v2_group_snapshot_open('category',$params);
  if(!isset($handle['build']))return v2_group_snapshot_page($handle,$group,$page);
  try{
  $d->exec('DROP TEMPORARY TABLE IF EXISTS category_selected');
  $d->exec('CREATE TEMPORARY TABLE category_selected(position INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,game_id INT UNSIGNED NOT NULL,category VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,platform VARCHAR(16) NOT NULL,KEY category_position(category,position)) ENGINE=InnoDB');

   v2_query('INSERT INTO category_selected(game_id,category,platform) SELECT g.id,'.$category.',g.platform'.$base.' ORDER BY '.$order,$args);
   $games=(int)$d->query('SELECT COUNT(*) FROM category_selected')->fetchColumn();

   $rows=$d->query('SELECT category,COUNT(*) matching,MIN(position) position,COUNT(DISTINCT platform) platforms,MIN(platform) platform FROM category_selected GROUP BY category ORDER BY position')->fetchAll();$groups=[];
   foreach($rows as $g){$key=$g['category'];$groups[]=['key'=>$key,'id'=>'category:'.bin2hex($key),'matching'=>(int)$g['matching'],'position'=>(int)$g['position'],'name'=>$key===''?'Uncategorized':ucwords(str_replace('_',' ',preg_replace('/^game_/','',$key))),'scope'=>(int)$g['platforms']>1?'Mobile + Steam':($g['platform']==='windows'?'Steam':'Mobile'),'category_label'=>''];}
   $snapshot=v2_group_snapshot_publish($handle,'category_selected','category',$groups,$games);
  }finally{fclose($handle['lock']);$d->exec('DROP TEMPORARY TABLE IF EXISTS category_selected');}
  return v2_group_snapshot_page($snapshot,$group,$page);
 });
}
