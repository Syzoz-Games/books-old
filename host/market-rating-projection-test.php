<?php
declare(strict_types=1);require __DIR__.'/market-rating-projection.php';
function same($actual,$expected,string $label):void{if($actual!==$expected)throw new LogicException($label);}
$rows=[['code'=>'US','name'=>'United States','rating'=>4.2,'status'=>'ok','checked_at'=>100],['code'=>'GB','name'=>'United Kingdom','rating'=>4.8,'status'=>'ok','checked_at'=>80]];
$canonical=['rating'=>4.3,'rating_count'=>100,'rating_source'=>'google_play','rating_scope'=>'US','rating_checked_at'=>101];
$r=v2_market_effective_us($rows,$canonical);same($r[0]['rating'],4.3,'new score');same($r[1],$rows[1],'other market preserved');same($r[0]['checked_at'],101,'US clock');
same(v2_market_effective_us($rows,array_replace($canonical,['rating_checked_at'=>100])),$rows,'equal clock');
same(v2_market_effective_us($rows,array_replace($canonical,['rating_checked_at'=>99])),$rows,'older clock');
$r=v2_market_effective_us($rows,array_replace($canonical,['rating'=>null,'rating_count'=>0]));same($r[0]['rating'],null,'zero clears');same($r[0]['status'],'not_rated','zero evidence');
foreach([['rating'=>null,'rating_count'=>null],['rating_source'=>'apkpure'],['rating_scope'=>'market_average'],['rating'=>6]] as $patch)same(v2_market_effective_us($rows,array_replace($canonical,$patch)),$rows,'non-authoritative observation preserved');
$r=v2_market_effective_us([$rows[1]],$canonical);same($r[0]['code'],'US','missing US projected');same($r[1],$rows[1],'other market preserved on insert');
echo "PASS: canonical US projection, clocks, explicit zero, non-US preservation\n";
$r=v2_market_effective_us($rows,array_replace($canonical,['rating_scope'=>'GB']));same($r[1]['rating'],4.3,'GB canonical projection');same($r[0],$rows[0],'GB does not rewrite US');
$r=v2_market_effective_us($rows,array_replace($canonical,['rating_scope'=>'MA']));same($r[0]['code'],'MA','new fallback country');same($r[0]['name'],'MA','unknown country label is honest');
$r=v2_market_effective_us($rows,array_replace($canonical,['rating_scope'=>'GB','rating'=>null,'rating_count'=>0]));same($r[1]['status'],'not_rated','GB zero projection');
echo "PASS: foreign storefront projection and preservation\n";
