<?php
declare(strict_types=1);
require __DIR__.'/steam-catalog-write.php';
require __DIR__.'/play-worker-patch.php';
require __DIR__.'/mobile-metrics-update.php';
function sparse_check(bool $condition,string $message):void{if(!$condition)throw new LogicException($message);}
$d=catalog_v2_db();
// Exact schema, connection-local shadow tables. No catalog rows or persistent schema are written.
foreach(['games','game_details','game_metrics','game_commerce','store_details','play_details','game_media','game_categories','facets','game_facets','store_detail_facets','review_samples'] as $table){
 $create=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];
 $create=preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$create);
 $create=implode("\n",array_filter(explode("\n",$create),fn($line)=>!str_starts_with(ltrim($line),'CONSTRAINT ')));
 $create=str_replace(",\n)","\n)",$create);
 $d->exec($create);
}
$d->beginTransaction();
try{
 $now=time();$date=1609459200;
 $row=['appid'=>4294967200,'type'=>'game','windows'=>true,'name'=>'Sparse release fixture','coming_soon'=>false,'release_ts'=>$date];
 $first=v2_apply_steam_catalog_batch([$row],$now-50);sparse_check($first['release_updated']===1,'Initial exact release missing');
 $id=(int)$d->query("SELECT id FROM games WHERE package='steam:4294967200'")->fetchColumn();
 $read=function()use($d,$id){return $d->query('SELECT is_upcoming,release_ts,store_release_ts,release_basis,store_release_checked_at FROM games WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);};
 unset($row['release_ts']);$row['coming_soon']=true;
 $r=v2_apply_steam_catalog_batch([$row],$now-40);$g=$read();sparse_check($r['release_updated']===1&&(int)$g['is_upcoming']===1&&(int)$g['release_ts']===$date&&$g['release_basis']==='store','Upcoming status-only update lost status/date');
 $row['coming_soon']=false;$r=v2_apply_steam_catalog_batch([$row],$now-30);$g=$read();sparse_check((int)$g['is_upcoming']===0&&(int)$g['release_ts']===$date,'Released status-only update erased date');
 sparse_check(!v2_update_steam_release($id,['checked_at'=>$now-40,'coming_soon'=>true,'release_ts'=>null]),'Stale release observation applied');
 sparse_check(v2_update_steam_release($id,['checked_at'=>$now-20,'coming_soon'=>true,'release_ts'=>null]),'Explicit date clear skipped');$g=$read();sparse_check($g['release_ts']===null&&$g['store_release_ts']===null&&$g['release_basis']==='unknown','Explicit date clear not honored');
 $new=$row;$new['appid']++;$new['coming_soon']=true;v2_apply_steam_catalog_batch([$new],$now-10);
 $newState=$d->query("SELECT is_upcoming,release_ts FROM games WHERE package='steam:4294967201'")->fetch(PDO::FETCH_ASSOC);sparse_check((int)$newState['is_upcoming']===1&&$newState['release_ts']===null,'Undated new upcoming title lost status');
 $m=v2_upsert_catalog_record(['provider'=>'google_play','package'=>'com.audit.sparse','checked_at'=>$now-10,'fields'=>['title'=>'Nullable display fixture']]);$mid=$m['id'];
 v2_save_play_worker_patch($mid,['package'=>'com.audit.sparse','checked_at'=>$now-10,'install_display'=>'5+'],true);
 v2_update_play_metrics($mid,['checked_at'=>$now-9,'install_count'=>0]);
 v2_save_play_worker_patch($mid,['package'=>'com.audit.sparse','checked_at'=>$now-9,'install_display'=>null],true);
 $display=$d->query('SELECT install_display FROM play_details WHERE game_id='.$mid)->fetchColumn();sparse_check($display===null,'Verified absent bucket did not clear stale label');
 sparse_check((int)$d->query('SELECT installs FROM game_metrics WHERE game_id='.$mid)->fetchColumn()===0,'Exact zero installs lost');
 v2_save_play_worker_patch($mid,['package'=>'com.audit.sparse','checked_at'=>$now-8,'install_display'=>'10+'],true);
 v2_save_play_worker_patch($mid,['package'=>'com.audit.sparse','checked_at'=>$now-7],true);
 sparse_check($d->query('SELECT install_display FROM play_details WHERE game_id='.$mid)->fetchColumn()==='10+','Absent display field erased saved label');
 if(isset($argv[1])){$source=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);$live=v2_apply_steam_catalog_batch($source['records'],$source['checked_at'],$source['details']);sparse_check($live['created']===count($source['records']),'Actual listing batch not saved in temporary tables');echo json_encode(['live_payload_rows'=>count($source['records']),'applied'=>$live,'temporary_tables_only'=>true]),PHP_EOL;}
 echo json_encode(['ok'=>true,'steam_status_only_preserves_date'=>true,'new_upcoming_without_date'=>true,'explicit_date_clear'=>true,'stale_release_rejected'=>true,'play_explicit_null_bucket'=>true,'exact_zero'=>true,'missing_bucket_preserved'=>true,'temporary_tables_only'=>true]),PHP_EOL;
}finally{$d->rollBack();}
