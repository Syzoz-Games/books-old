<?php
declare(strict_types=1);require __DIR__.'/update-envelope.php';require __DIR__.'/play-catalog-write.php';require __DIR__.'/steam-catalog-write.php';
function writer_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();$d->beginTransaction();$now=time();
try{
 $p='com.syzoz.writer'.bin2hex(random_bytes(6));$mobile=v2_upsert_catalog_record(['provider'=>'google_play','package'=>$p,'checked_at'=>$now-300,'fields'=>['title'=>'Writer audit']]);$id=$mobile['id'];
 $d->prepare("UPDATE game_metrics SET installs_source='old_source',installs_estimated=1,installs_max=999 WHERE game_id=?")->execute([$id]);
 v2_update_play_metrics($id,['checked_at'=>$now-200,'rating'=>4.5,'rating_count'=>10,'install_count'=>123,'availability'=>'live']);
 $get=function(int $id)use($d){$q=$d->prepare('SELECT * FROM game_metrics WHERE game_id=?');$q->execute([$id]);return $q->fetch();};
 $m=$get($id);writer_check($m['installs_source']==='google_play'&&(int)$m['installs_estimated']===0&&$m['installs_max']===null,'Install provenance/estimate state stale');
 v2_update_play_metrics($id,['checked_at'=>$now-100,'rating'=>null,'rating_count'=>0]);$m=$get($id);writer_check($m['rating']===null&&(int)$m['rating_count']===0&&$m['rating_source']==='google_play','Zero reviews left stale score');
 v2_update_play_metrics($id,['checked_at'=>$now-150,'rating'=>4.8,'rating_count'=>20]);$m=$get($id);writer_check($m['rating']===null&&(int)$m['rating_count']===0,'Late rating overwrote verified zero');
 v2_update_play_metrics($id,['checked_at'=>$now-80,'availability'=>'removed']);$m=$get($id);writer_check($m['rating']===null&&(int)$m['rating_count']===0&&(int)$m['installs']===123,'Removal erased measurements');
 v2_update_play_metrics($id,['checked_at'=>$now-50,'rating'=>4.7,'rating_count'=>7]);v2_update_play_metrics($id,['checked_at'=>$now-60,'rating_count'=>0]);$m=$get($id);writer_check((float)$m['rating']===4.7&&(int)$m['rating_count']===7,'Late zero split newer rating pair');
 $appid=random_int(4200000000,4290000000);$row=['appid'=>$appid,'name'=>'Steam writer audit','type'=>'game','windows'=>true];$detail=['schema'=>1,'appid'=>$appid,'checked_at'=>$now-200,'description'=>'Original','screenshots'=>['https://example.com/a.png','https://example.com/a.png']];v2_apply_steam_catalog_batch([$row],$now-200,[$detail]);
 $q=$d->prepare('SELECT id,availability FROM games WHERE package=?');$q->execute(['steam:'.$appid]);$game=$q->fetch();$sid=(int)$game['id'];writer_check($game['availability']==='live','Successful listing not marked live');
 $q=$d->prepare("SELECT COUNT(*) FROM game_media WHERE game_id=? AND source='steam' AND kind='screenshot'");$q->execute([$sid]);writer_check((int)$q->fetchColumn()===1,'Duplicate screenshot stored');
 $d->prepare("UPDATE games SET availability='removed',availability_checked_at=? WHERE id=?")->execute([$now-100,$sid]);v2_apply_steam_catalog_batch([$row],$now-150);$q=$d->prepare('SELECT availability FROM games WHERE id=?');$q->execute([$sid]);writer_check($q->fetchColumn()==='removed','Old observation undid removal');
 v2_upsert_catalog_record(['provider'=>'steam','package'=>'steam:'.$appid,'checked_at'=>$now-50,'fields'=>['card_image'=>'https://example.com/new-card.png']]);
 v2_save_steam_detail(['schema'=>1,'appid'=>$appid,'checked_at'=>$now-70,'description'=>'','card_image'=>'https://example.com/old-card.png']);$q=$d->prepare('SELECT description,card_image FROM game_details WHERE game_id=?');$q->execute([$sid]);$r=$q->fetch();writer_check($r['description']===''&&$r['card_image']==='https://example.com/new-card.png','Empty description or stale artwork wrong');
 v2_apply_steam_catalog_batch([$row],$now-20);$q=$d->prepare('SELECT availability FROM games WHERE id=?');$q->execute([$sid]);writer_check($q->fetchColumn()==='live','Verified relisting not restored');
 $labels=['ZZ writer '.bin2hex(random_bytes(4)),'AA writer '.bin2hex(random_bytes(4))];$first=v2_resolve_facet_ids($d,'tag',$labels);$second=v2_resolve_facet_ids($d,'tag',array_reverse($labels));writer_check($first===$second,'Facet identity/order unstable');
 writer_check(v2_replace_game_facets($d,$sid,'tag',$labels),'Initial facet relations not written');writer_check(!v2_replace_game_facets($d,$sid,'tag',array_reverse($labels)),'Unchanged facet set unnecessarily rewritten');
 v2_save_steam_detail(['schema'=>1,'appid'=>$appid,'checked_at'=>$now-1,'genres'=>$labels]);$q=$d->prepare("SELECT f.label FROM store_detail_facets s JOIN facets f ON f.id=s.facet_id WHERE s.game_id=? AND s.source='steam' AND s.kind='genre' ORDER BY s.position");$q->execute([$sid]);writer_check($q->fetchAll(PDO::FETCH_COLUMN)===$labels,'Provider facet order changed');
 echo json_encode(['ok'=>true,'zero_review_pair'=>true,'late_observation_guard'=>true,'install_provenance'=>true,'removed_metrics_retained'=>true,'steam_relisting'=>true,'media_deduplicated'=>true,'explicit_description_clear'=>true,'artwork_clock'=>true,'rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
