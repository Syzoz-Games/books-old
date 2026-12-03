<?php
declare(strict_types=1);
// Read-only bounded sampling. Does not launch provider refreshes or maintenance.
$root=$argv[1]??__DIR__;require $root.'/detail-read.php';
$d=catalog_v2_db();$d->exec('SET SESSION max_statement_time=4');
$ids=[];foreach(['mobile','windows'] as $platform)foreach(['live','removed'] as $availability){$q=$d->prepare('SELECT id FROM games WHERE platform=? AND availability=? ORDER BY id DESC LIMIT 12');$q->execute([$platform,$availability]);$ids=array_merge($ids,array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN)));}
foreach(['com.king.candycrushsaga','com.supercell.clashofclans','steam:570','steam:730'] as $package){$q=$d->prepare('SELECT id FROM games WHERE package=?');$q->execute([$package]);if($id=$q->fetchColumn())$ids[]=(int)$id;}
$ids=array_values(array_unique($ids));$issues=[];$storageWarnings=[];$counts=['sampled'=>count($ids),'canonical_field_checks'=>0,'removed_with_retained_ratings'=>0,'zero_review_counts'=>0];
$d->beginTransaction();try{
 foreach($ids as $id){$q=$d->prepare('SELECT * FROM catalog_cards WHERE id=?');$q->execute([$id]);$card=$q->fetch();$detail=v2_detail($card['package']);
  foreach(['title','developer','rating','rating_count','rating_source','rating_checked_at','installs','installs_source','installs_checked_at','release_ts','first_build_date','catalog_date','availability','icon','card_image'] as $field){$counts['canonical_field_checks']++;if($card[$field]!==$detail[$field])$issues[]=['package'=>$card['package'],'kind'=>'card_detail_mismatch','field'=>$field];}
  foreach(['play','apk','steam'] as $source){$shots=$detail[$source]['screenshots']??[];if(count($shots)!==count(array_unique($shots,SORT_STRING)))$issues[]=['package'=>$card['package'],'kind'=>'reader_duplicate_screenshots','source'=>$source];}
  if($card['availability']==='removed'&&$card['rating']!==null)$counts['removed_with_retained_ratings']++;
  if($card['rating_count']!==null&&(int)$card['rating_count']===0)$counts['zero_review_counts']++;
  if($card['platform']==='windows'&&$card['status']!=='upcoming'&&$card['release_ts']!==null){$label=$detail['steam']['release_label']??null;$stamp=is_string($label)?strtotime($label.' UTC'):false;if($stamp!==false&&gmdate('Y-m-d',$stamp)!==gmdate('Y-m-d',(int)$card['release_ts']))$issues[]=['package'=>$card['package'],'kind'=>'steam_rendered_release_label_mismatch','canonical_day'=>gmdate('Y-m-d',(int)$card['release_ts']),'detail_label'=>$label];}
 }
 if($ids){$q=$d->query('SELECT game_id,source,kind,COUNT(*) rows_count,COUNT(DISTINCT url) unique_urls FROM game_media WHERE url IS NOT NULL AND game_id IN ('.implode(',',$ids).') GROUP BY game_id,source,kind HAVING COUNT(*)>COUNT(DISTINCT url)');foreach($q as $row)$storageWarnings[]=['issue'=>'duplicate_media_url']+$row;}
 $views=[];foreach(['catalog_cards','catalog_games'] as $table){$q=$d->prepare('SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$table]);$views[$table]=$q->fetchColumn();}
 echo json_encode(['ok'=>!$issues,'sample'=>$counts,'views'=>$views,'issues'=>$issues,'storage_warnings'=>$storageWarnings,'scope'=>'Bounded sample, not a whole-database certification. No writes or provider requests.'],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),PHP_EOL;
}finally{$d->rollBack();}
