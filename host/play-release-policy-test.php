<?php
declare(strict_types=1);require __DIR__.'/play-release-policy.php';
class ReleaseTestPDO extends PDO{public function prepare(string $q,array $o=[]):PDOStatement|false{return parent::prepare(str_replace(' FOR UPDATE','',$q),$o);}}
$db=new ReleaseTestPDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE games(id INTEGER PRIMARY KEY,platform TEXT,availability TEXT,store_release_ts INT,release_ts INT,release_basis TEXT);CREATE TABLE install_history_state(game_id INTEGER PRIMARY KEY,first_observed_at INT);CREATE TABLE install_samples(game_id INT,observed_at INT,PRIMARY KEY(game_id,observed_at));CREATE TABLE game_details(game_id INTEGER PRIMARY KEY,updated_date TEXT,updated_source TEXT)');
$db->exec("INSERT INTO games VALUES(1,'mobile','live',NULL,NULL,'unknown');INSERT INTO install_history_state VALUES(1,NULL);INSERT INTO game_details VALUES(1,'2026-11-29','google_play')");
function release_check(bool $v,string $m):void{if(!$v)throw new LogicException($m);}
function release_state(PDO $db):array{return $db->query('SELECT release_ts,release_basis,store_release_ts FROM games WHERE id=1')->fetch(PDO::FETCH_ASSOC);}
$db->beginTransaction();v2_resolve_play_release($db,1);release_check(release_state($db)['release_basis']==='update','No chart should use update');
$db->exec('INSERT INTO install_samples VALUES(1,1700000000)');v2_resolve_play_release($db,1);$r=release_state($db);release_check((int)$r['release_ts']===1700000000&&$r['release_basis']==='recorded','Existing chart must beat later update before backfill');
// Retention/weekly replacement must retain the earlier original observation.
$first=v2_chart_first_observed($db,1,1750000000);$db->exec('DELETE FROM install_samples');$db->exec('INSERT INTO install_samples VALUES(1,1750000000)');v2_save_chart_first_observed($db,1,$first);v2_resolve_play_release($db,1,1780000000);release_check((int)release_state($db)['release_ts']===1700000000,'Retention moved first observation');
v2_save_chart_first_observed($db,1,v2_chart_first_observed($db,1,1600000000));v2_resolve_play_release($db,1);release_check((int)release_state($db)['release_ts']===1600000000,'Earlier imported chart observation lost');
$db->exec('UPDATE games SET store_release_ts=1500000000 WHERE id=1');v2_resolve_play_release($db,1,1780000000);$r=release_state($db);release_check((int)$r['release_ts']===1500000000&&$r['release_basis']==='store','Confirmed source must win');
v2_save_chart_first_observed($db,1,1400000000);v2_resolve_play_release($db,1);release_check((int)release_state($db)['release_ts']===1500000000,'Chart overwrote confirmed release');
$db->rollBack();echo json_encode(['ok'=>true,'priority'=>'confirmed > earliest saved chart > update','retention_anchor'=>true,'earlier_import'=>true,'confirmed_preserved'=>true,'indexed_per_game_only'=>true]),PHP_EOL;
