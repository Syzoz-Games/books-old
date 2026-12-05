<?php
declare(strict_types=1);
require __DIR__.'/release-backfill.php';
$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
foreach(['games','pipeline_control','play_release_sources'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$ddl=preg_replace('/,\n\s*CONSTRAINT [^\n]+/','',$ddl);
 $d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
$schema=file_get_contents(__DIR__.'/release-backfill-schema.sql');$d->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',$schema));
$d->exec('INSERT INTO pipeline_control(id,paused) VALUES(1,1)');
$packages=[];for($i=0;count($packages)<3;$i++){$p='com.release.test'.$i;if(crc32($p)%60===3)$packages[]=$p;}
foreach($packages as $i=>$p)$d->prepare("INSERT INTO games(id,package,platform,title,availability,release_ts,store_release_ts,release_basis) VALUES(?,?,'mobile','Unchanged title',?,1577836800,1577836800,'store')")->execute([$i+1,$p,$i===0?'removed':'live']);
$d->exec("INSERT INTO games(id,package,platform,title) VALUES(4,'steam:123','windows','Steam untouched')");
$d->exec("INSERT INTO games(id,package,platform,title) VALUES(5,'not_a_package','mobile','Malformed legacy identity')");
function rb_assert(bool $v,string $m):void{if(!$v)throw new LogicException($m);}
$d->beginTransaction();
try{
 $run=release_backfill_request(['action'=>'prepare']);rb_assert($run['total']===4,'Must snapshot mobile games including removed');$id=$run['run'];
 rb_assert(release_backfill_status($d,$id)['counts']['excluded']===1,'Malformed legacy identity was not isolated');
 rb_assert(release_backfill_request(['action'=>'prepare'])['run']===$id,'Prepare replay duplicated run');
 $claim=release_backfill_request(['action'=>'claim','run'=>$id,'slot'=>3]);rb_assert(count($claim['packages'])===3,'Missing claim identities');
 $at=time();$results=[$packages[0]=>['state'=>'found','reason'=>'released','checked_at'=>$at,'release'=>['release_ts'=>1541030400,'release_date'=>'2018-11-01','release_source'=>'appstorespy']],$packages[1]=>['state'=>'missing','reason'=>'not_found','checked_at'=>$at],$packages[2]=>['state'=>'retry','reason'=>'http_429','checked_at'=>$at]];
 $submit=['action'=>'submit','run'=>$id,'slot'=>3,'lease_token'=>$claim['lease_token'],'results'=>$results,'retry_after'=>60];
 $receipt=release_backfill_request($submit);rb_assert($receipt['counts']===['found'=>1,'missing'=>1,'retry'=>1],'Bad outcome counts');
 $rows=$d->query('SELECT id,title,availability,release_ts FROM games ORDER BY id')->fetchAll();
 rb_assert((int)$rows[0]['release_ts']===1541030400&&$rows[0]['availability']==='removed'&&$rows[0]['title']==='Unchanged title','Date update changed other fields');
 rb_assert((int)$rows[1]['release_ts']===1577836800&&(int)$rows[2]['release_ts']===1577836800,'Missing/throttle erased old dates');
 rb_assert(release_backfill_request($submit)['replayed']===true,'Lost-ack replay not idempotent');
 $bad=$submit;$bad['results'][$packages[0]]['release']['release_ts']=1609459200;$bad['results'][$packages[0]]['release']['release_date']='2021-01-01';$rejected=false;
 try{release_backfill_request($bad);}catch(DomainException $e){$rejected=true;}rb_assert($rejected,'Conflicting replay accepted');
 rb_assert(release_backfill_request(['action'=>'claim','run'=>$id,'slot'=>3])['state']==='waiting','Throttled item skipped or retried immediately');
 rb_assert(release_backfill_request(['action'=>'finish','run'=>$id])['pending']===1,'Pending retry reported complete');
 $d->exec('UPDATE release_backfill_items SET next_at=0 WHERE game_id=3');$retry=release_backfill_request(['action'=>'claim','run'=>$id,'slot'=>3]);
 rb_assert($retry['packages']===[$packages[2]],'Resume refetched completed games');
 $d->exec('UPDATE release_backfill_items SET lease_until=0 WHERE game_id=3');$recovered=release_backfill_request(['action'=>'claim','run'=>$id,'slot'=>3]);rb_assert($recovered['lease_token']!==$retry['lease_token'],'Expired lease not recovered');
 $finish=['action'=>'submit','run'=>$id,'slot'=>3,'lease_token'=>$recovered['lease_token'],'results'=>[$packages[2]=>$results[$packages[1]]]];
 rb_assert(release_backfill_request($finish)['state']==='committed','Recovered lease not saved');
 rb_assert(release_backfill_request(['action'=>'finish','run'=>$id])['state']==='completed','Finished run not complete');
 rb_assert(release_backfill_request(['action'=>'prepare'])['run']===$id,'Default rerun refetched completed pass');
 // A full 50-game batch must mix retries and fresh work without losing either.
 $bulk=[];for($i=0;count($bulk)<60;$i++){$p='com.release.bulk'.$i;if(crc32($p)%60===4)$bulk[]=$p;}
 foreach($bulk as $i=>$p){
  $game=100+$i;$state=$i<20?'retry':'pending';
  $d->prepare("INSERT INTO games(id,package,platform,title) VALUES(?,?,'mobile','Bulk test')")->execute([$game,$p]);
  $d->prepare('INSERT INTO release_backfill_items(run_id,game_id,worker_slot,state) VALUES(?,?,4,?)')->execute([$id,$game,$state]);
 }
 $large=release_backfill_request(['action'=>'claim','run'=>$id,'slot'=>4,'batch_size'=>50]);
 rb_assert(count($large['packages'])===50,'Large batch was truncated');
 rb_assert(count(array_intersect($large['packages'],array_slice($bulk,20)))===40,'Retries starved fresh work');
 $bulkResults=[];foreach($large['packages'] as $p)$bulkResults[$p]=['state'=>'retry','reason'=>'network','checked_at'=>time()];
 $bulkSubmit=['action'=>'submit','run'=>$id,'slot'=>4,'lease_token'=>$large['lease_token'],'results'=>$bulkResults,'retry_after'=>15];
 rb_assert(release_backfill_request($bulkSubmit)['counts']['retry']===50,'Large submission lost outcomes');
 rb_assert(release_backfill_request($bulkSubmit)['replayed']===true,'Large replay not idempotent');
 $next=release_backfill_request(['action'=>'claim','run'=>$id,'slot'=>4,'batch_size'=>50]);
 rb_assert(count($next['packages'])===10,'Remaining retries lost');
 $d->exec('UPDATE pipeline_control SET paused=0 WHERE id=1');$rejected=false;try{release_backfill_request(['action'=>'claim','run'=>$id,'slot'=>3]);}catch(DomainException $e){$rejected=true;}rb_assert($rejected,'Backfill allowed while normal loop active');
 echo json_encode(['ok'=>true,'only_release_fields'=>true,'removed_included'=>true,'steam_excluded'=>true,'missing_preserved'=>true,'throttles_retry'=>true,'idempotent'=>true,'lease_recovery'=>true,'resume_without_refetch'=>true,'pause_guard'=>true]),"\n";
}finally{$d->rollBack();}
