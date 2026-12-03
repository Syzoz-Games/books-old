<?php
declare(strict_types=1);
require_once __DIR__.'/market-read.php';
/** Validate independent country observations; missing rows are never synthesized as zero. */
function v2_validate_market_rows(array $rows,bool $existingOnly=false):array {
    $markets=rating_markets();$seen=[];
    if(!array_is_list($rows)||count($rows)>count($markets))throw new InvalidArgumentException('Invalid market row collection');
    foreach($rows as $row){
        if(!is_array($row)||array_diff(array_keys($row),['code','rating','status','checked_at']))throw new InvalidArgumentException('Invalid market row');
        $code=$row['code']??null;$status=$row['status']??null;$score=$row['rating']??null;$at=$row['checked_at']??null;
        if(!is_string($code)||!isset($markets[$code])||isset($seen[$code])||($existingOnly&&$code==='US')||!is_int($at)||$at<1||$at>time()+300||!in_array($status,['ok','not_rated','unavailable'],true)||($status==='ok'?(!is_int($score)&&!is_float($score)||!is_finite((float)$score)||$score<1||$score>5):$score!==null))throw new InvalidArgumentException('Invalid market observation');
        $seen[$code]=true;
    }
    return $rows;
}
/** Both site full snapshots and worker subsets share per-row ordering clocks. */
function v2_apply_market_rows(PDO $d,int $id,array $rows,bool $existingOnly=false):array {
    if(!$d->inTransaction())throw new LogicException('Market rows require a parent transaction');
    $rows=v2_validate_market_rows($rows,$existingOnly);$markets=rating_markets();$positions=array_flip(array_keys($markets));
    $q=$d->prepare('SELECT market_code,checked_at FROM game_market_ratings WHERE game_id=? FOR UPDATE');$q->execute([$id]);$existing=[];foreach($q as $row)$existing[$row['market_code']]=$row['checked_at'];
    if($existingOnly)foreach($rows as $row)if(!array_key_exists($row['code'],$existing))throw new InvalidArgumentException('Market was not previously saved for this game');
    $saved=0;$deferred=0;
    foreach($rows as $row){
        $code=$row['code'];$at=$row['checked_at'];
        if($row['status']==='unavailable'){
            $deferred++;
            if(!$existingOnly&&!array_key_exists($code,$existing)){$d->prepare('INSERT IGNORE INTO rating_markets(code,name) VALUES(?,?)')->execute([$code,$markets[$code]]);$d->prepare("INSERT IGNORE INTO game_market_ratings(game_id,market_code,position,rating,status,checked_at) VALUES(?,?,?,NULL,'unavailable',NULL)")->execute([$id,$code,$positions[$code]]);}
            continue;
        }
        if(array_key_exists($code,$existing)&&$existing[$code]!==null&&(int)$existing[$code]>=$at)continue;
        $d->prepare('INSERT IGNORE INTO rating_markets(code,name) VALUES(?,?)')->execute([$code,$markets[$code]]);
        $put=$d->prepare('INSERT INTO game_market_ratings(game_id,market_code,position,rating,status,checked_at) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE position=VALUES(position),rating=VALUES(rating),status=VALUES(status),checked_at=VALUES(checked_at)');
        $put->execute([$id,$code,$positions[$code],$row['rating'],$row['status'],$at]);$saved++;
    }
    return ['saved'=>$saved,'deferred'=>$deferred];
}
