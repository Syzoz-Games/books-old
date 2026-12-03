<?php
declare(strict_types=1);require_once __DIR__.'/catalog-record-write.php';require_once __DIR__.'/steam-update-batch.php';require_once __DIR__.'/steam-release-write.php';
/** Adapter for successful Windows-game observations; transport/auth and discovery eligibility remain outside. */
function v2_apply_steam_catalog_batch(array $rows,int $observedAt,array $details=[],?array $history=null):array {
 if($observedAt<1||$observedAt>time()+300||!array_is_list($rows)||!$rows||count($rows)>5000)throw new InvalidArgumentException('Invalid Steam catalog observation');
 $records=[];$seen=[];foreach($rows as $row){$id=$row['appid']??null;if(!is_int($id)||$id<1||$id>4294967295||isset($seen[$id])||($row['type']??null)!=='game'||!in_array($row['windows']??null,[true,1],true))throw new InvalidArgumentException('Expected unique Windows game observations');$seen[$id]=true;
  steam_metadata_fields($row);steam_tag_fields($row);v2_steam_rating_fields($row);steam_install_fields($row);$update=steam_update_fields($row);
  $fields=['title'=>$row['name']??null,'url'=>'https://store.steampowered.com/app/'.$id.'/'];
  foreach(['developer','category','version','price','ads_supported','iap','architectures','tags','is_free'] as $key)if(array_key_exists($key,$row)&&$row[$key]!==null)$fields[$key]=$row[$key];
  if(isset($row['size'])){if(!is_int($row['size'])||$row['size']<0||$row['size']>9007199254740991)throw new InvalidArgumentException('Invalid size');$fields['size']=(string)$row['size'];}
  if(array_key_exists('icon',$row)){if(!is_string($row['icon'])||!steam_icon_valid($row['icon'],$id))throw new InvalidArgumentException('Invalid Steam icon');$fields['icon']=$row['icon']===''?null:str_replace('https://cdn.akamai.steamstatic.com/steamcommunity/public/images/apps/','https://shared.fastly.steamstatic.com/community_assets/images/apps/',$row['icon']);}
  if($update!==null){$fields['updated_date']=gmdate('Y-m-d\TH:i:s\Z',$update[0]);$fields['updated_source']=$update[1];}
  $record=['provider'=>'steam','package'=>'steam:'.$id,'checked_at'=>$observedAt,'fields'=>$fields];v2_validate_catalog_record($record);$records[$id]=$record;
 }
 steam_detail_documents($details,$rows);ksort($records,SORT_NUMERIC);$db=catalog_v2_db();return v2_atomic($db,function()use($db,$records,$rows,$details,$history,$observedAt){$ids=[];$metadata=0;$created=0;
  foreach($records as $appid=>$record){$r=v2_upsert_catalog_record($record);$ids[$appid]=$r['id'];$metadata+=(int)$r['applied'];$created+=(int)$r['created'];}
  $availability=0;$releases=0;foreach($rows as $row){$id=$ids[$row['appid']];$q=$db->prepare("UPDATE games SET availability='live',availability_source='steam_store',availability_checked_at=? WHERE id=? AND COALESCE(availability_checked_at,0)<?");$q->execute([$observedAt,$id,$observedAt]);$availability+=$q->rowCount();if(array_key_exists('coming_soon',$row)){$release=['checked_at'=>$observedAt,'coming_soon'=>$row['coming_soon']];if(array_key_exists('release_ts',$row))$release['release_ts']=$row['release_ts'];$releases+=(int)v2_update_steam_release($id,$release);}
   // Collector summary text is a fallback only; listing documents own the full description.
   if(!empty($row['description']))$db->prepare("UPDATE game_details SET description=? WHERE game_id=? AND (description IS NULL OR description='')")->execute([$row['description'],$id]);
  }
  $out=v2_apply_steam_updates($rows,$details,$history);$out['created']=$created;$out['metadata_updated']=$metadata;$out['release_updated']=$releases;$out['availability_updated']=$availability;$out['metric_fields_updated']=$availability;return $out;
 });
}
