<?php
declare(strict_types=1);
require __DIR__.'/pipeline-submit.php';
// Connection-local shadows: exercise the real receipt writer without production changes.
$d=catalog_v2_db();
$d->exec('CREATE TEMPORARY TABLE games(id INT PRIMARY KEY,package VARCHAR(250),platform VARCHAR(16),title VARCHAR(255),availability VARCHAR(16)) ENGINE=InnoDB');
foreach(['pipeline_batches','pipeline_observation_issues'] as $table){$ddl=$d->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl));}
$d->exec("INSERT INTO games VALUES(1,'com.legacy.bad.','mobile','Keep saved title','live'),(2,'com.fixture.good','mobile','Keep other title','removed')");
$token=str_repeat('a',64);$now=time();
$d->prepare("INSERT INTO pipeline_batches(id,cycle_id,provider,game_ids,lease_token,lease_until) VALUES(1,1,'google_play','[1,2]',?,?)")->execute([$token,$now+600]);
$before=$d->query('SELECT * FROM games ORDER BY id')->fetchAll();
$deferred=['com.legacy.bad.'=>['code'=>'invalid_saved_identity','checked_at'=>$now],'com.fixture.good'=>['code'=>'play_non_game_category','category'=>'TOOLS','checked_at'=>$now]];
$first=pipeline_submit_play(1,1,$token,[],$deferred);
if($first['deferred_observations']!==2)throw new LogicException('Incomplete outcome receipt');
if(pipeline_submit_play(1,1,$token,[],$deferred)!==$first)throw new LogicException('Replay changed receipt');
if($d->query('SELECT * FROM games ORDER BY id')->fetchAll()!==$before)throw new LogicException('Saved catalog data changed');
if($d->query('SELECT state FROM pipeline_batches WHERE id=1')->fetchColumn()!=='done')throw new LogicException('Batch did not complete');
if((int)$d->query('SELECT MAX(attempts) FROM pipeline_observation_issues')->fetchColumn()!==1)throw new LogicException('Replay duplicated issue');
try{pipeline_validate_outcomes('google_play',['com.fixture.good'],[],['com.fixture.good'=>['code'=>'invalid_saved_identity','checked_at'=>$now]]);throw new LogicException('Valid identity falsely deferred');}catch(InvalidArgumentException $expected){}
echo json_encode(['ok'=>true,'temporary_tables_only'=>true,'saved_data_preserved'=>true,'exact_replay'=>true,'invalid_identity_audited'=>true,'valid_identity_protected'=>true]),PHP_EOL;
