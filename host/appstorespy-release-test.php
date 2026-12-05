<?php
declare(strict_types=1);
require __DIR__.'/mobile-metrics-update.php';
$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
foreach(['games','game_metrics','play_release_sources'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];
 $ddl=preg_replace('/,\n\s*CONSTRAINT [^\n]+/','',$ddl);
 $d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
$d->exec("INSERT INTO games(id,package,platform,title,store_release_ts,release_ts,release_basis,store_release_checked_at) VALUES(1,'com.example.spy','mobile','Source priority test',1577836800,1577836800,'store',100)");
$d->exec('INSERT INTO game_metrics(game_id) VALUES(1)');
function spy_assert(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
function spy_state(PDO $d):array{return $d->query('SELECT store_release_ts,s.source store_release_source,store_release_checked_at,release_ts FROM games g LEFT JOIN play_release_sources s ON s.game_id=g.id WHERE g.id=1')->fetch(PDO::FETCH_ASSOC);}
v2_update_play_metrics(1,['checked_at'=>200,'release_ts'=>1541030400,'release_source'=>'appstorespy']);
$r=spy_state($d);spy_assert((int)$r['store_release_ts']===1541030400&&$r['store_release_source']==='appstorespy','AppStoreSpy must replace Play and persist provenance');
foreach([1796401953,1400000000,null] as $fallback){
 v2_update_play_metrics(1,['checked_at'=>300,'release_ts'=>$fallback]);
 spy_assert(spy_state($d)===$r,'Website/region fallback overwrote preferred source or its clock');
}
v2_update_play_metrics(1,['checked_at'=>150,'release_ts'=>1500000000,'release_source'=>'appstorespy']);
spy_assert(spy_state($d)===$r,'Stale preferred-source observation accepted');
v2_update_play_metrics(1,['checked_at'=>250,'release_ts'=>1600000000,'release_source'=>'appstorespy']);
spy_assert((int)spy_state($d)['store_release_ts']===1600000000,'A corrected preferred-source date must replace old date even when later');
$r=spy_state($d);
v2_update_play_metrics(1,['checked_at'=>400,'availability'=>'removed','release_ts'=>1500000000,'release_source'=>'appstorespy']);
spy_assert(spy_state($d)===$r,'Removal changed release date');
$bad=false;try{v2_update_play_metrics(1,['checked_at'=>500,'release_ts'=>1500000000,'release_source'=>'untrusted']);}catch(InvalidArgumentException $e){$bad=true;}
spy_assert($bad&&spy_state($d)===$r,'Invalid source accepted');
echo json_encode(['ok'=>true,'appstorespy_first'=>true,'source_persisted'=>true,'fallback_preserves'=>true,'corrections_supported'=>true,'stale_fenced'=>true,'temporary_tables_only'=>true]),PHP_EOL;
