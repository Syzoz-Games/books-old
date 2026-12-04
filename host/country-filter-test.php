<?php
declare(strict_types=1);
// Read-only production integration: candidate reader, existing country index.
require '/home/syzondmr/catalog-migration/browse.php';
$helper=file_get_contents(__DIR__.'/country-filter.php');$helper=str_replace('v2_country_','country_test_country_',$helper);eval(substr($helper,5));
$title=file_get_contents(__DIR__.'/title-page.php');$title=str_replace(['v2_title_page(','v2_country_'],['country_test_title_page(','country_test_country_'],$title);eval(substr($title,5));
$source=file_get_contents(__DIR__.'/browse.php');$source=str_replace('v2_country_','country_test_country_',$source);
$source=preg_replace('/require_once __DIR__\.\x27[^\x27]+\x27;/','',$source);
$source=str_replace(['v2_games_query(','v2_games(','v2_query(','v2_title_page('],['country_test_games_query(','country_test_games(','country_test_query(','country_test_title_page('],$source);eval(substr($source,5));
$db=catalog_v2_db();$db->exec('SET SESSION max_statement_time=15');
function country_check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
foreach([[],123,'ZZ','US,all','US,','us'] as $bad){try{country_test_country_filter($bad);throw new RuntimeException('Invalid filter accepted');}catch(InvalidArgumentException $e){}}
country_check(country_test_country_filter('US,BR,US')===['BR','US'],'Normalization failed');
v2_atomic($db,function()use($db){
 $base=['platform'=>'mobile','order'=>'all'];
 $a=country_test_games($base);$b=v2_games($base);country_check($a===$b,'Default All changed catalog');
 foreach(['BR','US,BR','none','none,BR'] as $selection){
  $started=microtime(true);$out=country_test_games($base+['countries'=>$selection]);$ms=round(1000*(microtime(true)-$started),2);
  $values=country_test_country_filter($selection);$args=[];$condition=country_test_country_condition($values,$args);
  $expected=(int)v2_query("SELECT COUNT(*) FROM games g WHERE g.platform='mobile' AND ".$condition,$args)->fetchColumn();country_check($out['total']===$expected,'Incorrect filtered total');
  $ids=array_column($out['games'],'id');country_check(count($ids)===count(array_unique($ids)),'Duplicate multi-country games');
  if($ids)country_check((int)v2_query('SELECT COUNT(*) FROM games g WHERE g.id IN ('.implode(',',array_fill(0,count($ids),'?')).') AND '.$condition,array_merge($ids,$args))->fetchColumn()===count($ids),'Nonmatching game returned');
  echo json_encode(['countries'=>$selection,'total'=>$out['total'],'rows'=>count($ids),'ms'=>$ms]),PHP_EOL;
 }
 foreach(['created','title_desc','rating_desc','installs_desc'] as $order){
  $out=country_test_games(['platform'=>'mobile','countries'=>'BR','order'=>$order,'page'=>2]);
  foreach($out['games'] as $g)country_check((int)v2_query("SELECT COUNT(*) FROM game_market_ratings WHERE game_id=? AND market_code='BR' AND status='ok' AND rating BETWEEN 1 AND 5 AND checked_at>0",[$g['id']])->fetchColumn()===1,'Sort escaped country filter');
 }
 country_check(country_test_games(['platform'=>'windows','countries'=>'BR','order'=>'all'])['total']===0,'Windows matched mobile rating country');
 $explain=country_test_games($base+['countries'=>'BR'],function($db,$sql,$count,$args,$order){return v2_query('EXPLAIN SELECT g.id'.$sql.' ORDER BY '.$order.' LIMIT 100',$args)->fetchAll(PDO::FETCH_ASSOC);});
 echo json_encode(['query_plan'=>$explain,'ok'=>true]),PHP_EOL;
});
