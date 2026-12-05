<?php
declare(strict_types=1);require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/transactions.php';
function v2_play_read(int $id,string $package):?array{
 return v2_atomic(catalog_v2_db(),fn()=>v2_play_read_snapshot($id,$package));
}
function v2_play_read_snapshot(int $id,string $package):?array{
 $d=catalog_v2_db();$q=$d->prepare("SELECT p.*,g.release_ts,g.release_basis,rs.source store_release_source,s.release_label,s.checked_at FROM play_details p JOIN games g ON g.id=p.game_id JOIN store_details s ON s.game_id=p.game_id AND s.source='play' LEFT JOIN play_release_sources rs ON rs.game_id=g.id WHERE p.game_id=?");$q->execute([$id]);$r=$q->fetch();if(!$r)return null;
 $out=['package'=>$package,'source'=>$r['source'],'checked_at'=>$r['checked_at']===null?null:(int)$r['checked_at'],'install_display'=>$r['install_display'],'release_date'=>$r['release_ts']===null?$r['release_label']:gmdate('M j, Y',(int)$r['release_ts']),'release_ts'=>$r['release_ts']===null?null:(int)$r['release_ts'],'release_basis'=>$r['release_basis'],'category'=>$r['category'],'publisher_url'=>$r['publisher_url'],'screenshots'=>[],'video'=>null];
 $out['release_source']=$r['store_release_source']??($r['release_basis']==='store'?'google_play':null);
 $q=$d->prepare("SELECT kind,url,properties FROM game_media WHERE game_id=? AND source='play' ORDER BY kind,position");$q->execute([$id]);foreach($q as $media){if($media['kind']==='screenshot')$out['screenshots'][]=$media['url'];elseif($media['kind']==='video')$out['video']=$media['properties']===null?$media['url']:json_decode($media['properties'],true,64,JSON_THROW_ON_ERROR);}
 $out['screenshots']=array_values(array_unique($out['screenshots'],SORT_STRING));return $out;
}
function v2_version_read(int $id):?array{
 return v2_atomic(catalog_v2_db(),fn()=>v2_version_read_snapshot($id));
}
function v2_version_read_snapshot(int $id):?array{
 $d=catalog_v2_db();$q=$d->prepare('SELECT checked_at,scope FROM version_history_state WHERE game_id=?');$q->execute([$id]);$s=$q->fetch();if(!$s)return null;
 $q=$d->prepare('SELECT version,code,architectures,size,type,updated,min_sdk,download_url FROM game_versions WHERE game_id=? ORDER BY position');$q->execute([$id]);$versions=[];foreach($q as $r){$r['architectures']=json_decode($r['architectures']??'[]',true,32,JSON_THROW_ON_ERROR);$r['size']=$r['size']===null?null:(int)$r['size'];$versions[]=$r;}return ['versions'=>$versions,'checked_at'=>$s['checked_at']===null?null:(int)$s['checked_at'],'scope'=>$s['scope']];
}
function v2_apk_read(int $id):?array{
 return v2_atomic(catalog_v2_db(),fn()=>v2_apk_read_snapshot($id));
}
function v2_apk_read_snapshot(int $id):?array{
 $d=catalog_v2_db();$q=$d->prepare('SELECT c.ads_supported,c.is_free,c.price,c.iap,c.iap_range,x.architectures,a.checked_at FROM apk_details a JOIN game_commerce c ON c.game_id=a.game_id JOIN game_details x ON x.game_id=a.game_id WHERE a.game_id=?');$q->execute([$id]);$r=$q->fetch();if(!$r)return null;if($r['iap']!==null)$r['iap_range']=(bool)$r['iap']?$r['iap_range']:null;unset($r['iap']);foreach(['ads_supported','is_free'] as $k)$r[$k]=$r[$k]===null?null:(bool)$r[$k];foreach(['architectures'] as $k)$r[$k]=json_decode($r[$k]??'[]',true,64,JSON_THROW_ON_ERROR);$q=$d->prepare("SELECT url FROM game_media WHERE game_id=? AND source='apk' AND kind='screenshot' ORDER BY position");$q->execute([$id]);$r['screenshots']=array_values(array_unique($q->fetchAll(PDO::FETCH_COLUMN),SORT_STRING));return $r;
}

/** Single-game commerce projection; never included in card/list queries. */
function v2_iap_range_read(int $id):?string{
 $q=catalog_v2_db()->prepare('SELECT iap_range FROM game_commerce WHERE game_id=?');$q->execute([$id]);$value=$q->fetchColumn();return is_string($value)&&trim($value)!==''?$value:null;
}
