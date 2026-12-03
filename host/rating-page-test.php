<?php
declare(strict_types=1);
require '/home/syzondmr/catalog-migration/browse.php';
require __DIR__.'/rating-page.php';
$source=file_get_contents(__DIR__.'/browse.php');$source=preg_replace('/require_once __DIR__\.\x27[^\x27]+\x27;/','',$source);$source=str_replace(['v2_query(','v2_games_query(','v2_games('],['rating_test_query(','rating_test_games_query(','rating_test_games('],$source);eval(substr($source,5));
$d=catalog_v2_db();$d->exec('SET SESSION max_statement_time=2');
if(($argv[1]??'')==='timing'){
 foreach([['platform'=>'mobile','order'=>'rating_asc'],['platform'=>'mobile','order'=>'rating_desc'],['platform'=>'windows','order'=>'rating_asc'],['platform'=>'mobile','order'=>'rating_asc','availability'=>'removed'],['platform'=>'mobile','order'=>'rating_asc','page'=>100]] as $r){$t=microtime(true);try{$v=rating_test_games($r);echo json_encode(['request'=>$r,'ms'=>round(1000*(microtime(true)-$t),1),'rows'=>count($v['games']),'first_rating'=>$v['games'][0]['rating']??null]),PHP_EOL;}catch(Throwable $e){echo json_encode(['request'=>$r,'ms'=>round(1000*(microtime(true)-$t),1),'error'=>$e->getMessage()]),PHP_EOL;}}
 exit;
}
// Connection-local fixture, no live data writes. Deliberately many rating/install ties and nulls.
$d->exec('CREATE TEMPORARY TABLE games(id INT PRIMARY KEY,package VARCHAR(50),platform VARCHAR(16),availability VARCHAR(16),KEY(package))');
$d->exec('CREATE TEMPORARY TABLE game_metrics(game_id INT PRIMARY KEY,rating DOUBLE NULL,installs BIGINT NULL,KEY highest_rating(rating,game_id),KEY most_installed(installs,game_id))');
$q=$d->prepare('INSERT INTO games VALUES(?,?,?,?)');$m=$d->prepare('INSERT INTO game_metrics VALUES(?,?,?)');
for($id=1;$id<=650;$id++){$q->execute([$id,sprintf('fixture.%04d',651-$id),$id%3?'mobile':'windows',$id%4?'live':'removed']);$m->execute([$id,$id%5===0?null:sprintf('%.17g',($id%7)/2+0.12345678901234567),$id%11===0?null:($id%17)*100]);}
$cases=0;foreach(['all','mobile','windows'] as $platform)foreach(['all','live','removed'] as $availability)foreach([false,true] as $descending)foreach([0,100,200,500,700] as $offset){
 $where=[];$args=[];if($platform!=='all'){$where[]='g.platform=?';$args[]=$platform;}if($availability!=='all'){$where[]='g.availability=?';$args[]=$availability;}
 $base=' FROM game_metrics m FORCE INDEX(highest_rating) STRAIGHT_JOIN games g ON g.id=m.game_id'.($where?' WHERE '.implode(' AND ',$where):'');
 $actual=v2_rating_page($base,$args,$descending,$offset);
 $reference=v2_query('SELECT g.id'.$base.' ORDER BY m.rating IS NULL,m.rating '.($descending?'DESC':'ASC').',m.installs IS NULL,m.installs DESC,g.package LIMIT 100 OFFSET '.$offset,$args)->fetchAll();
 if($actual!==$reference)throw new LogicException('Rating parity mismatch '.json_encode([$platform,$availability,$descending,$offset]));$cases++;
}
echo json_encode(['ok'=>true,'fixture_cases'=>$cases,'null_ties_platform_availability_offsets'=>true,'production_writes'=>false]),PHP_EOL;
