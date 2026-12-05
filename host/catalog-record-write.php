<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';require_once __DIR__.'/transactions.php';require_once __DIR__.'/mobile-write.php';
/** Field ownership is shared by worker adapters and administrative edits. */
function v2_catalog_fields():array {
 return [
  'games'=>['title'=>1024,'developer'=>1024,'category'=>255],
  'game_details'=>['url'=>'url','icon'=>'url','card_image'=>'url','artwork_fallback'=>'url','version'=>255,'size'=>255,'updated_date'=>100,'updated_source'=>64,'tags'=>'labels','architectures'=>'labels'],
  'game_commerce'=>['is_free'=>'bool','price'=>255,'ads_supported'=>'bool','iap'=>'bool','iap_range'=>'iap_range'],
 ];
}
function v2_validate_catalog_record(array $r):array {
 $provider=$r['provider']??null;$platform=match($provider){'google_play','apkpure'=>'mobile','steam'=>'windows',default=>throw new InvalidArgumentException('Invalid catalog provider')};
 $package=$r['package']??null;if(!is_string($package)||strlen($package)>250||!preg_match($platform==='windows'?'/^steam:[1-9][0-9]{0,9}$/D':'/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/D',$package)||($platform==='windows'&&(int)substr($package,6)>4294967295))throw new InvalidArgumentException('Invalid package');
 $at=$r['checked_at']??null;if(!is_int($at)||$at<1||$at>time()+300)throw new InvalidArgumentException('Invalid catalog timestamp');
 $fields=$r['fields']??null;if(!is_array($fields)||!$fields||array_is_list($fields))throw new InvalidArgumentException('No catalog fields');
 if(array_key_exists('iap_range',$fields)&&!array_key_exists('iap',$fields))throw new InvalidArgumentException('IAP range requires its observed flag');
 if(array_key_exists('iap',$fields)&&$fields['iap']!==true)$fields['iap_range']=null;
 $rules=[];foreach(v2_catalog_fields() as $table=>$columns)foreach($columns as $name=>$type)$rules[$name]=[$table,$type];$normalized=[];
 foreach($fields as $name=>$value){if(!isset($rules[$name]))throw new InvalidArgumentException('Unknown catalog field: '.$name);[$table,$type]=$rules[$name];
  if($name==='title'&&(!is_string($value)||trim($value)===''))throw new InvalidArgumentException('Title is required');
  if($value!==null){
   if($type==='bool'){if(!is_bool($value))throw new InvalidArgumentException('Invalid flag '.$name);$value=(int)$value;}
   elseif($type==='labels'){if(!is_array($value)||!array_is_list($value)||count($value)>1000)throw new InvalidArgumentException('Invalid labels');foreach($value as $label)if(!is_string($label)||!preg_match('//u',$label)||mb_strlen($label)>255||trim($label)==='')throw new InvalidArgumentException('Invalid label');$value=json_encode(array_values(array_unique($value)),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
   elseif($type==='iap_range'){if(!is_string($value)||strlen($value)>8192||!preg_match('//u',$value))throw new InvalidArgumentException('Invalid IAP range');$value=trim($value);if($value==='')$value=null;}
   elseif($type==='url'){if(!is_string($value)||strlen($value)>8192||!filter_var($value,FILTER_VALIDATE_URL)||!in_array(parse_url($value,PHP_URL_SCHEME),['https','http'],true))throw new InvalidArgumentException('Invalid URL '.$name);}
   elseif(!is_string($value)||!preg_match('//u',$value)||mb_strlen($value)>$type)throw new InvalidArgumentException('Invalid text '.$name);
  }
  $normalized[$table][$name]=$value;
 }
 return compact('platform','provider','package','at','normalized');
}
function v2_replace_game_facets(PDO $db,int $id,string $kind,array $labels):bool {
 $desired=array_values(array_unique(array_values(v2_resolve_facet_ids($db,$kind,$labels))));sort($desired,SORT_NUMERIC);
 $q=$db->prepare('SELECT gf.facet_id FROM game_facets gf JOIN facets f ON f.id=gf.facet_id WHERE gf.game_id=? AND f.kind=? ORDER BY gf.facet_id');$q->execute([$id,$kind]);
 if(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))===$desired)return false;
 $db->prepare('DELETE gf FROM game_facets gf JOIN facets f ON f.id=gf.facet_id WHERE gf.game_id=? AND f.kind=?')->execute([$id,$kind]);
 foreach($desired as $facet)$db->prepare('INSERT INTO game_facets(game_id,facet_id) VALUES(?,?)')->execute([$id,$facet]);return true;
}

/** Missing keys preserve data; explicit null clears nullable fields; [] replaces a collection. */
function v2_upsert_catalog_record(array $record,array $existingChildren=[]):array {
 $v=v2_validate_catalog_record($record);$db=catalog_v2_db();return v2_atomic($db,function()use($db,$v,$existingChildren){extract($v,EXTR_SKIP);
  $q=$db->prepare('SELECT id,platform,catalog_checked_at FROM games WHERE package=? FOR UPDATE');$q->execute([$package]);$game=$q->fetch();$created=false;
  if(!$game){if(!isset($normalized['games']['title']))throw new InvalidArgumentException('New game requires a title');$db->prepare('INSERT INTO games(package,platform,title,first_seen_at) VALUES(?,?,?,UTC_TIMESTAMP())')->execute([$package,$platform,$normalized['games']['title']]);$game=['id'=>(int)$db->lastInsertId(),'platform'=>$platform,'catalog_checked_at'=>null];$created=true;}
  if($game['platform']!==$platform)throw new InvalidArgumentException('Provider does not own this game');$id=(int)$game['id'];
  if($at<=(int)($game['catalog_checked_at']??0))return ['id'=>$id,'created'=>false,'applied'=>false];
  if(!isset($existingChildren[$id]))foreach(['game_details','game_commerce','game_metrics'] as $table)$db->prepare("INSERT INTO $table(game_id) VALUES(?) ON DUPLICATE KEY UPDATE game_id=VALUES(game_id)")->execute([$id]);
  $normalized['games']['catalog_checked_at']=$at;
  foreach($normalized as $table=>$fields){$set=implode(',',array_map(fn($k)=>"`$k`=?",array_keys($fields)));$db->prepare("UPDATE $table SET $set WHERE ".($table==='games'?'id':'game_id').'=?')->execute([...array_values($fields),$id]);}
  foreach(['tags'=>'tag','architectures'=>'engine'] as $field=>$kind)if($platform==='windows'&&array_key_exists($field,$normalized['game_details']??[]))v2_replace_game_facets($db,$id,$kind,json_decode($normalized['game_details'][$field]??'[]',true,64,JSON_THROW_ON_ERROR));
  return ['id'=>$id,'created'=>$created,'applied'=>true];
 });
}
