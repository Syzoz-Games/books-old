<?php
declare(strict_types=1);require_once __DIR__.'/market-row-write.php';
function verify(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
$d=catalog_v2_db();
$d->exec('CREATE TEMPORARY TABLE game_market_ratings(game_id BIGINT NOT NULL,market_code VARCHAR(2),position INT,rating DOUBLE NULL,status VARCHAR(30),checked_at BIGINT NULL,PRIMARY KEY(game_id,market_code))');
$d->exec('CREATE TEMPORARY TABLE rating_markets(code VARCHAR(2) PRIMARY KEY,name VARCHAR(80))');
$d->exec("INSERT INTO game_market_ratings VALUES(1,'GB',1,4.1,'ok',100)");
$apply=function($score,$status,$at)use($d){return v2_atomic($d,fn()=>v2_apply_market_rows($d,1,[['code'=>'GB','rating'=>$score,'status'=>$status,'checked_at'=>$at]],true));};
$apply(4.5,'ok',200);$apply(2.0,'ok',150);$apply(null,'unavailable',300);
$row=$d->query('SELECT * FROM game_market_ratings')->fetch();verify((float)$row['rating']===4.5&&(int)$row['checked_at']===200,'Late/failed row erased saved observation');
$apply(null,'not_rated',400);$row=$d->query('SELECT * FROM game_market_ratings')->fetch();verify($row['rating']===null&&$row['status']==='not_rated'&&(int)$row['checked_at']===400,'Explicit zero not saved');
foreach(['US','DE'] as $code){try{v2_atomic($d,fn()=>v2_apply_market_rows($d,1,[['code'=>$code,'rating'=>4,'status'=>'ok','checked_at'=>500]],true));throw new RuntimeException('Accepted forbidden market');}catch(InvalidArgumentException $expected){}}
// A late full snapshot uses the same clocked helper and cannot overwrite worker rows.
v2_atomic($d,fn()=>v2_apply_market_rows($d,1,[['code'=>'GB','rating'=>2.5,'status'=>'ok','checked_at'=>250]],false));
verify($d->query('SELECT rating FROM game_market_ratings')->fetchColumn()===null,'Old full snapshot overwrote newer worker zero');
echo "PASS market row clocks, unavailable preservation, explicit zero, membership and US protection\n";
