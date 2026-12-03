<?php
declare(strict_types=1);
require __DIR__.'/play-release-policy.php';
if(($argv[1]??'')==='--sqlite'){
 class HistoryReleasePDO extends Pdo\Sqlite{public function prepare(string $q,array $o=[]):PDOStatement|false{$q=str_replace(' FOR UPDATE','',$q);if(str_contains($q,' ON DUPLICATE KEY UPDATE ')){$q=str_replace(' ON DUPLICATE KEY UPDATE ',' ON CONFLICT DO UPDATE SET ',$q);$q=preg_replace('/VALUES\((\w+)\)/','excluded.$1',$q);}return parent::prepare($q,$o);}}
 $db=new HistoryReleasePDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$db->createFunction('UNHEX',static fn($v)=>hex2bin($v),1);
 function catalog_v2_db():PDO{global $db;return $db;}
 function v2_atomic(PDO $db,callable $fn):mixed{$db->beginTransaction();try{$r=$fn();$db->commit();return $r;}catch(Throwable $e){$db->rollBack();throw $e;}}
 function v2_trends_growth_fingerprint(array $ids):string{return '';}
 function v2_advance_trends_growth():void{}
 $contract=file_get_contents($argv[2]??'');$begin=strpos($contract,'function history_validate(');$end=strpos($contract,'function history_receive(',$begin);if($begin===false||$end===false)throw new RuntimeException('Supply current install-history.php source');eval(substr($contract,$begin,$end-$begin));
}else{require __DIR__.'/bootstrap.php';require __DIR__.'/transactions.php';require __DIR__.'/generation.php';require '/home/syzondmr/apkpure-explorer/install-history.php';$db=catalog_v2_db();}
$writer=file_get_contents(__DIR__.'/history-write.php');eval(substr($writer,strpos($writer,'function v2_history_growth(')));
foreach([
 'games(id INT PRIMARY KEY,package VARCHAR(250),platform VARCHAR(16),availability VARCHAR(16),store_release_ts BIGINT,release_ts BIGINT,release_basis VARCHAR(16))',
 'game_details(game_id INT PRIMARY KEY,updated_date VARCHAR(100),updated_source VARCHAR(64))',
 'install_history_state(game_id INT PRIMARY KEY,revision BIGINT,payload_hash BLOB,uploaded_at BIGINT,growth_refresh_at BIGINT,first_observed_at BIGINT)',
 'install_samples(game_id INT,observed_at BIGINT,total_installs BIGINT,period INT,PRIMARY KEY(game_id,observed_at))',
 'growth_rates(game_id INT,window_days INT,observed_at BIGINT,previous_at BIGINT,gained BIGINT,days DOUBLE,daily_rate DOUBLE,PRIMARY KEY(game_id,window_days))',
 'catalog_index_state(name VARCHAR(64) PRIMARY KEY,source_generation VARCHAR(64),ready INT)'
] as $table)$db->exec('CREATE TEMPORARY TABLE '.$table);
$db->exec("INSERT INTO games VALUES(1,'com.fixture.chart','mobile','live',NULL,NULL,'unknown');INSERT INTO game_details VALUES(1,'2026-11-29','google_play')");
function history_release_check(bool $v,string $m):void{if(!$v)throw new LogicException($m);}
$base=1700000000;$send=static function(int $rev,array $points,string $mode='merge')use($base):array{return v2_history_receive(['schema'=>1,'mode'=>$mode,'games'=>[['package'=>'com.fixture.chart','revision'=>$rev,'points'=>array_map(static fn($p)=>['observed_at'=>$p[0],'total_installs'=>$p[1],'period'=>$p[2]??1],$points)]]]);};
$read=static fn()=>$db->query('SELECT release_ts,release_basis FROM games WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$send(1,[[$base,0]]);history_release_check((int)$read()['release_ts']===$base&&$read()['release_basis']==='recorded','Zero-install first observation');
$send(2,[[$base+600,2]]);history_release_check((int)$read()['release_ts']===$base,'Same-day merge lost first observation');
$send(3,[[$base+86400*7,12,7]],'replace');history_release_check((int)$read()['release_ts']===$base,'Weekly replacement moved anchor');
history_release_check($send(3,[[$base+86400*7,12,7]],'replace')['skipped_games']===1,'Equal replay not skipped');
$send(2,[[$base-86400,1]]);history_release_check((int)$read()['release_ts']===$base,'Stale input changed anchor');
try{$send(3,[[$base-86400,1]],'replace');throw new LogicException('Equal conflicting revision accepted');}catch(DomainException $expected){}
$send(4,[],'replace');history_release_check($read()['release_basis']==='update'&&(int)$db->query('SELECT COUNT(*) FROM install_samples')->fetchColumn()===0&&$db->query('SELECT first_observed_at FROM install_history_state')->fetchColumn()===null,'Explicit empty replacement did not remove chart provenance');
$send(5,[[$base+86400*10,20]]);history_release_check((int)$read()['release_ts']===$base+86400*10,'New chart after explicit clear reused deleted anchor');
$db->exec("UPDATE games SET store_release_ts=1500000000,release_ts=1500000000,release_basis='store' WHERE id=1");$send(6,[[$base-86400,5]],'replace');history_release_check((int)$read()['release_ts']===1500000000&&$read()['release_basis']==='store','History replaced confirmed release');
$db->exec("UPDATE games SET availability='removed',store_release_ts=NULL,release_ts=1550000000,release_basis='update' WHERE id=1");$send(7,[[$base-86400*2,3]],'replace');history_release_check((int)$read()['release_ts']===1550000000&&$read()['release_basis']==='update','History rewrote removed-game release');
echo json_encode(['ok'=>true,'actual_history_writer'=>true,'actual_validation_contract'=>true,'zero_baseline'=>true,'merge_replace_retention'=>true,'equal_stale_fencing'=>true,'explicit_empty_clear'=>true,'confirmed_release_preserved'=>true,'temporary_tables_only'=>true]),PHP_EOL;
