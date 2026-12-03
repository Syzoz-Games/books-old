<?php
declare(strict_types=1);require_once __DIR__.'/catalog-record-write.php';
/** Legacy file-detail enrichment for existing mobile games; no separate ratings or commerce copy. */
function v2_apply_apk_observation(string $package,array $input):array {
 $at=$input['checked_at']??null;$screens=$input['screenshots']??null;
 if(!is_int($at)||$at<1||$at>time()+300||!is_array($screens)||!array_is_list($screens)||count($screens)>256)throw new InvalidArgumentException('Invalid APK observation');
 if(array_diff(array_keys($input),['checked_at','screenshots','rating','ads_supported','iap_range','is_free','price','version','version_code','architectures','min_sdk','target_sdk','file_type','size','updated','content_rating','permissions']))throw new InvalidArgumentException('Unknown APK observation field');
 foreach($screens as $url)if(!is_string($url)||strlen($url)>8192||parse_url($url,PHP_URL_SCHEME)!=='https'||!filter_var($url,FILTER_VALIDATE_URL))throw new InvalidArgumentException('Invalid APK screenshot');$screens=array_values(array_unique($screens));
 $fields=[];foreach(['ads_supported','is_free'] as $name)if(isset($input[$name])){if(!is_bool($input[$name]))throw new InvalidArgumentException('Invalid APK flag');$fields[$name]=$input[$name];}
 foreach(['price'=>'price','version'=>'version','updated'=>'updated_date','architectures'=>'architectures'] as $from=>$to)if(isset($input[$from]))$fields[$to]=$input[$from];
 if(isset($input['size'])){$size=$input['size'];if(is_int($size)&&$size>=0)$size=(string)$size;if(!is_string($size)||!preg_match('/^(?:0|[1-9][0-9]{0,18})$/D',$size)||filter_var($size,FILTER_VALIDATE_INT)===false)throw new InvalidArgumentException('Invalid APK size');$fields['size']=$size;}
 $range=$input['iap_range']??null;if($range!==null&&(!is_string($range)||strlen($range)>8192||!preg_match('//u',$range)))throw new InvalidArgumentException('Invalid IAP range');if($range!==null&&trim($range)!==''){$fields['iap']=true;$fields['iap_range']=trim($range);}
 // APK parser conflates absent and null source labels: unknown preserves the canonical pair.
 // Validate identity/timestamp even for media-only observations.
 v2_validate_catalog_record(['provider'=>'apkpure','package'=>$package,'checked_at'=>$at,'fields'=>$fields?:['architectures'=>null]]);
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$package,$at,$screens,$fields){
  $q=$d->prepare("SELECT id FROM games WHERE package=? AND platform='mobile' FOR UPDATE");$q->execute([$package]);$id=$q->fetchColumn();if($id===false)throw new InvalidArgumentException('Discover game before APK enrichment');$id=(int)$id;
  $q=$d->prepare('SELECT checked_at FROM apk_details WHERE game_id=?');$q->execute([$id]);$old=$q->fetchColumn();if($old!==false&&$old!==null&&(int)$old>=$at)return ['applied'=>false,'metadata_updated'=>0,'details_saved'=>0];
  $core=$fields?v2_upsert_catalog_record(['provider'=>'apkpure','package'=>$package,'checked_at'=>$at,'fields'=>$fields]):['applied'=>false];
  $cols=['game_id','checked_at'];$values=[$id,$at];v2_upsert_rows($d,'apk_details',$cols,[$values]);
  $d->prepare("DELETE FROM game_media WHERE game_id=? AND source='apk' AND kind='screenshot'")->execute([$id]);$media=[];foreach($screens as $i=>$url)$media[]=[$id,'apk','screenshot',$i,$url,null];v2_upsert_rows($d,'game_media',['game_id','source','kind','position','url','properties'],$media);
  return ['applied'=>true,'metadata_updated'=>(int)$core['applied'],'details_saved'=>1];
 });
}
