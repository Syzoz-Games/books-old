<?php
declare(strict_types=1);
// The retired catalog release API must not mutate saved dates, even for an old worker.
require __DIR__.'/pipeline-protocol.php';
$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
foreach(['pipeline_control','pipeline_cycles','games'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];
 $ddl=preg_replace('/,\n\s*CONSTRAINT [^\n]+/','',$ddl);
 $d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
$d->beginTransaction();
try{
 $d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(1,'play',1)");
 $d->exec('INSERT INTO pipeline_control(id,active_cycle,paused) VALUES(1,1,0)');
 $d->exec("INSERT INTO games(id,package,platform,title,availability,release_basis,release_ts,store_release_ts) VALUES(1,'com.release.frozen','mobile','Frozen date','live','store',1541030400,1541030400)");
 $before=$d->query('SELECT * FROM games WHERE id=1')->fetch();
 $base=['schema'=>2,'cycle'=>1,'provider'=>'google_play','slot'=>0];
 if(pipeline_request($base+['action'=>'release-current'])!==['games'=>[]])throw new LogicException('Normal worker consumed date-maintenance candidates');
 foreach(['release-submit','appstorespy-submit'] as $action){
  $blocked=false;try{pipeline_request($base+['action'=>$action,'results'=>['com.release.frozen'=>['release_ts'=>1577836800]]]);}catch(DomainException $expected){$blocked=true;}
  if(!$blocked)throw new LogicException('Retired date writer still accepted submission');
 }
 if($before!==$d->query('SELECT * FROM games WHERE id=1')->fetch())throw new LogicException('Normal release request changed saved game');
 echo json_encode(['ok'=>true,'normal_release_queue_disabled'=>true,'old_submissions_rejected'=>true,'saved_date_unchanged'=>true,'isolated'=>true]),PHP_EOL;
}finally{$d->rollBack();}
