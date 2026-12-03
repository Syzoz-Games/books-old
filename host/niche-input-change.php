<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';

/** Fingerprint only the exact fields consumed by export-niche-input.php. Not stored. */
function v2_niche_update_fingerprint(array $request):string {
    $kind=$request['kind']??null;$packages=[];
    $records=$request['records']??[];
    if(is_array($records)&&count($records)>5000)throw new InvalidArgumentException('Update batch is too large');
    if(in_array($kind,['play_details','apk'],true)&&is_string($request['package']??null))$packages[]=$request['package'];
    elseif($kind==='google_play'&&is_array($records))$packages=array_keys($records);
    elseif(in_array($kind,['core','steam','steam_metrics'],true)&&is_array($records))foreach($records as $row){
        if(!is_array($row))continue;
        if($kind==='core'&&is_string($row['package']??null))$packages[]=$row['package'];
        elseif(in_array($kind,['steam','steam_metrics'],true)&&is_int($row['appid']??null))$packages[]='steam:'.$row['appid'];
    }
    $packages=array_values(array_unique(array_filter($packages,fn($p)=>is_string($p)&&strlen($p)<=250)));sort($packages,SORT_STRING);
    $hash=hash_init('sha256');$d=catalog_v2_db();
    foreach(array_chunk($packages,200) as $batch){
        $q=$d->prepare("SELECT g.id,g.package,COALESCE(g.title,''),COALESCE(g.category,''),LEFT(COALESCE(x.description,''),2500),m.installs,m.rating_count FROM games g LEFT JOIN game_details x ON x.game_id=g.id LEFT JOIN game_metrics m ON m.game_id=g.id WHERE g.package IN (".implode(',',array_fill(0,count($batch),'?')).') ORDER BY g.id');$q->execute($batch);
        foreach($q->fetchAll(PDO::FETCH_NUM) as $row)hash_update($hash,json_encode($row,JSON_THROW_ON_ERROR)."\n");
    }
    // Only wishlist order participates in family-anchor selection. Other Steam
    // rankings remain cache changes, but do not invalidate niche memberships.
    if($kind==='rankings'||($kind==='steam'&&isset($request['rankings']))){
        hash_update($hash,"wishlists\n");
        $q=$d->query("SELECT game_id,position FROM store_rankings WHERE list='popularwishlistfile' ORDER BY game_id");
        while($row=$q->fetch(PDO::FETCH_NUM))hash_update($hash,json_encode($row,JSON_THROW_ON_ERROR)."\n");
    }
    return hash_final($hash);
}
