<?php
declare(strict_types=1);require __DIR__.'/mobile-metrics-update.php';
$d=catalog_v2_db();if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
foreach(['games','game_metrics'] as $table){$ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$ddl=preg_replace('/,\n\s*CONSTRAINT [^\n]+/','',$ddl);$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));}
$d->exec("INSERT INTO games(id,package,platform,title,store_release_ts,release_ts,release_basis,store_release_checked_at) VALUES(1,'com.example.regional','mobile','Regional release test',1796307918,1796307918,'store',100)");$d->exec('INSERT INTO game_metrics(game_id) VALUES(1)');
function regional_assert(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
function regional_date(PDO $d):int{return (int)$d->query('SELECT store_release_ts FROM games WHERE id=1')->fetchColumn();}
v2_update_play_metrics(1,['checked_at'=>200,'release_ts'=>1792967973]);regional_assert(regional_date($d)===1792967973,'Earlier Brazilian release not applied');
v2_update_play_metrics(1,['checked_at'=>300,'release_ts'=>1796307918]);regional_assert(regional_date($d)===1792967973,'Later US observation overwrote earlier release');
v2_update_play_metrics(1,['checked_at'=>400,'release_ts'=>null]);regional_assert(regional_date($d)===1792967973,'Absent release cleared earlier confirmation');
v2_update_play_metrics(1,['checked_at'=>150,'release_ts'=>1600000000]);regional_assert(regional_date($d)===1792967973,'Stale observation bypassed clock');
regional_assert((int)$d->query('SELECT store_release_checked_at FROM games WHERE id=1')->fetchColumn()===300,'Latest observed release clock lost');
echo json_encode(['ok'=>true,'earlier_confirmed_release_saved'=>true,'later_regional_release_preserves_earliest'=>true,'missing_preserves'=>true,'stale_fenced'=>true,'temporary_tables_only'=>true]),PHP_EOL;
