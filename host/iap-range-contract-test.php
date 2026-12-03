<?php
declare(strict_types=1);
require __DIR__.'/catalog-record-write.php';require __DIR__.'/apk-write.php';require __DIR__.'/mobile-read.php';require __DIR__.'/iap-range-copy.php';
function iap_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();
// Temporary schemas only: shared host catalog data and schema are untouched.
foreach(['games','game_details','game_metrics','game_commerce','apk_details','game_media'] as $table){
 $create=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$create=preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$create);
 $create=implode("\n",array_filter(explode("\n",$create),fn($line)=>!str_starts_with(ltrim($line),'CONSTRAINT ')));$create=str_replace(",\n)","\n)",$create);$d->exec($create);
}
$d->exec('ALTER TABLE game_commerce ADD COLUMN IF NOT EXISTS iap_range TEXT NULL');
$d->exec('ALTER TABLE apk_details ADD COLUMN IF NOT EXISTS iap_range TEXT NULL');
$d->beginTransaction();try{
 $t=time()-100;$package='com.audit.iap';$record=['provider'=>'google_play','package'=>$package,'checked_at'=>$t,'fields'=>['title'=>'IAP fixture','iap'=>true,'iap_range'=>'$0.99–$9.99']];$result=v2_upsert_catalog_record($record);$id=$result['id'];
 $read=function()use($d,$id){return $d->query('SELECT iap,iap_range FROM game_commerce WHERE game_id='.$id)->fetch(PDO::FETCH_ASSOC);};
 iap_check(v2_iap_range_read($id)==='$0.99–$9.99','Play-only range requires APK row');
 $record['checked_at']++;$record['fields']=['title'=>'Renamed'];v2_upsert_catalog_record($record);iap_check($read()['iap_range']==='$0.99–$9.99','Missing pair erased range');
 $record['checked_at']++;$record['fields']=['iap'=>true,'iap_range'=>null];v2_upsert_catalog_record($record);iap_check((int)$read()['iap']===1&&$read()['iap_range']===null,'True/unknown range invalid');
 $record['checked_at']++;$record['fields']=['iap'=>true,'iap_range'=>'$2–$20'];v2_upsert_catalog_record($record);
 $record['checked_at']++;$record['fields']=['iap'=>false];v2_upsert_catalog_record($record);iap_check((int)$read()['iap']===0&&$read()['iap_range']===null,'False did not clear range');
 $old=['checked_at'=>$t+1,'screenshots'=>[],'iap_range'=>'$1–$99'];v2_apply_apk_observation($package,$old);iap_check((int)$read()['iap']===0&&$read()['iap_range']===null,'Stale APK replaced newer Play pair');
 $fresh=['checked_at'=>$t+10,'screenshots'=>[],'iap_range'=>'$4–$40'];v2_apply_apk_observation($package,$fresh);iap_check((int)$read()['iap']===1&&$read()['iap_range']==='$4–$40','Fresh APK range not canonical');
 iap_check($d->query('SELECT iap_range FROM apk_details WHERE game_id='.$id)->fetchColumn()===null,'APK writer still duplicated range');
 iap_check(v2_apk_read($id)['iap_range']==='$4–$40','Compatibility reader did not read canonical range');
 foreach([null,'','   '] as $unknown){$fresh['checked_at']++;$fresh['iap_range']=$unknown;v2_apply_apk_observation($package,$fresh);iap_check((int)$read()['iap']===1&&$read()['iap_range']==='$4–$40','Unknown APK label overwrote pair');}
 $record['checked_at']=$t+30;$record['fields']=['iap'=>false,'iap_range'=>'stale'];v2_upsert_catalog_record($record);iap_check($read()['iap_range']===null,'False retained contradictory range');
 foreach([['iap_range'=>'$1'],['iap'=>true,'iap_range'=>str_repeat('a',8193)],['iap'=>true,'iap_range'=>123]] as $bad){try{v2_validate_catalog_record(['provider'=>'google_play','package'=>$package,'checked_at'=>$t,'fields'=>$bad]);throw new LogicException('Invalid range accepted');}catch(InvalidArgumentException $e){}}
 // Bounded migration copies only enabled ranges and preserves canonical replacements.
 $base=(int)$d->query('SELECT MAX(id) FROM games')->fetchColumn()+100;
 foreach([[1,1,null,'old enabled'],[2,0,null,'old disabled'],[3,1,'new canonical','old stale'],[4,null,null,'old unknown']] as [$n,$flag,$canonical,$legacy]){$mid=$base+$n;$d->prepare('INSERT INTO game_commerce(game_id,iap,iap_range) VALUES(?,?,?)')->execute([$mid,$flag,$canonical]);$d->prepare('INSERT INTO apk_details(game_id,iap_range) VALUES(?,?)')->execute([$mid,$legacy]);}
 $copy=v2_copy_legacy_iap_ranges($d,$base,2);iap_check($copy['scanned']===2&&$copy['copied']===1&&$copy['after']===$base+2,'Copy cursor or enabled scope wrong');
 v2_copy_legacy_iap_ranges($d,$base+2,2);$rows=$d->query('SELECT iap_range FROM game_commerce WHERE game_id>'.$base.' ORDER BY game_id')->fetchAll(PDO::FETCH_COLUMN);iap_check($rows===['old enabled',null,'new canonical',null],'Migration changed disabled/unknown/new values');
 echo json_encode(['ok'=>true,'canonical_pair'=>true,'true_unknown'=>true,'false_clears'=>true,'missing_preserves'=>true,'stale_apk_rejected'=>true,'apk_unknown_preserves'=>true,'no_duplicate_write'=>true,'canonical_compatibility_read'=>true,'bounded_migration'=>true,'temporary_tables_only'=>true]),PHP_EOL;
}finally{$d->rollBack();}
