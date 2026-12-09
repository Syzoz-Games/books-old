<?php
declare(strict_types=1);require_once __DIR__.'/bootstrap.php';
function v2_upsert_rows(PDO $d,string $table,array $cols,array $rows):void{
 foreach(array_chunk($rows,200) as $batch){$values=[];foreach($batch as $r)array_push($values,...$r);$q='INSERT INTO '.$table.' ('.implode(',',$cols).') VALUES '.implode(',',array_fill(0,count($batch),'('.implode(',',array_fill(0,count($cols),'?')).')')).' ON DUPLICATE KEY UPDATE '.implode(',',array_map(fn($c)=>$c.'=VALUES('.$c.')',$cols));$d->prepare($q)->execute($values);}
}
/** Read existing dictionary IDs without taking an exclusive update lock on every shared label. */
function v2_resolve_facet_ids(PDO $db,string $kind,array $labels):array {
 if(!$db->inTransaction())throw new LogicException('Facet resolution requires a transaction');
 $labels=array_values(array_unique($labels));sort($labels,SORT_STRING);$ids=[];
 if(!$labels)return [];
 // Keep each original column-versus-parameter comparison: a derived-label
 // join could change collation rules. Ordinals preserve the requested spelling
 // when the dictionary matches case/accent variants to the same ID.
 // Keep the lookup inside this transaction; a cross-transaction cache could
 // retain an ID whose inserting transaction was subsequently rolled back.
 $found=[];
 foreach(array_chunk($labels,200) as $chunk){
  $parts=[];$params=[];foreach($chunk as $i=>$label){$parts[]='SELECT '.$i.' AS ordinal,(SELECT id FROM facets WHERE kind=? AND label=?) AS id';array_push($params,$kind,$label);}
  $find=$db->prepare(implode(' UNION ALL ',$parts));$find->execute($params);
  foreach($find as $row)$found[$chunk[(int)$row['ordinal']]]=$row['id'];
 }
 $insert=$db->prepare('INSERT IGNORE INTO facets(kind,label) VALUES(?,?)');$current=$db->prepare('SELECT id FROM facets WHERE kind=? AND label=? LOCK IN SHARE MODE');
 foreach($labels as $label){$id=$found[$label]??null;if($id===null){$insert->execute([$kind,$label]);$current->execute([$kind,$label]);$id=$current->fetchColumn();if($id===false)throw new RuntimeException('Facet identity unavailable');}$ids[$label]=(int)$id;}
 return $ids;
}
function v2_save_play(int $id,array $a,?string $baseDescription,bool $listingOnly=false):int{
 return v2_save_play_batch([['id'=>$id,'data'=>$a,'description'=>$baseDescription,'listing_only'=>$listingOnly]]);
}
function v2_save_play_batch(array $items,int $attempt=0):int{
 if(!$items)return 0;
 $latest=[];foreach($items as $item){$id=(int)$item['id'];if(!isset($latest[$id])||(int)($item['data']['checked_at']??0)>(int)($latest[$id]['data']['checked_at']??0))$latest[$id]=$item;}$items=array_values($latest);
 $d=catalog_v2_db();$own=!$d->inTransaction();if($own)$d->beginTransaction();
 try{
  $ids=array_column($items,'id');sort($ids,SORT_NUMERIC);$marks=implode(',',array_fill(0,count($ids),'?'));
  // Serialize writes for each game in a consistent order, including first-time child inserts.
  $q=$d->prepare('SELECT id,catalog_checked_at FROM games WHERE id IN ('.$marks.') ORDER BY id FOR UPDATE');$q->execute($ids);$catalogClocks=$q->fetchAll(PDO::FETCH_KEY_PAIR);
  $q=$d->prepare("SELECT game_id,checked_at FROM store_details WHERE source='play' AND game_id IN ($marks)");$q->execute($ids);$old=array_column($q->fetchAll(),'checked_at','game_id');
  $stores=[];$details=[];$media=[];$replace=[];$descriptions=[];
  foreach($items as $item){$id=$item['id'];$a=$item['data'];if(isset($old[$id])&&(int)$old[$id]>=(int)($a['checked_at']??0))continue;
   $description=$a['description']??null;if(is_string($description)&&$description!=='')$descriptions[]=[$id,$description];$stores[]=[$id,'play',isset($a['release_ts'])?null:($a['release_date']??null),$a['checked_at']??null];
   if((int)($a['checked_at']??0)<(int)($catalogClocks[$id]??0))continue;
   $details[]=[$id,$a['publisher_url']??null,$a['install_display']??null,$a['category']??null,$a['source']??null,(int)$item['listing_only']];$replace[]=$id;
   foreach(array_values(array_unique($a['screenshots']??[])) as $i=>$url)$media[]=[$id,'play','screenshot',$i,$url,null];
   if(isset($a['video']))$media[]=[$id,'play','video',0,is_string($a['video'])?$a['video']:null,is_string($a['video'])?null:json_encode($a['video'],JSON_THROW_ON_ERROR)];
  }
  v2_upsert_rows($d,'store_details',['game_id','source','release_label','checked_at'],$stores);
  v2_upsert_rows($d,'game_details',['game_id','description'],$descriptions);
  v2_upsert_rows($d,'play_details',['game_id','publisher_url','install_display','category','source','listing_only'],$details);
  if($replace)$d->prepare("DELETE FROM game_media WHERE source='play' AND game_id IN (".implode(',',array_fill(0,count($replace),'?')).')')->execute($replace);
  v2_upsert_rows($d,'game_media',['game_id','source','kind','position','url','properties'],$media);if($own)$d->commit();return count($replace);
 }catch(Throwable $e){
  if($own&&$d->inTransaction())$d->rollBack();
  if($own&&$e instanceof PDOException&&in_array((int)($e->errorInfo[1]??0),[1205,1213],true)&&$attempt<3){usleep(50000*(1<<$attempt));return v2_save_play_batch($items,$attempt+1);}
  throw $e;
 }
}
