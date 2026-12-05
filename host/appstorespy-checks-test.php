<?php
declare(strict_types=1);
require __DIR__.'/pipeline-protocol.php';require __DIR__.'/appstorespy-checks.php';
$d=catalog_v2_db();if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
foreach(['games','game_metrics','play_release_sources','play_release_search','play_appstorespy_checks'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$ddl=preg_replace('/,\n\s*CONSTRAINT [^\n]+/','',$ddl);$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
function sc_assert(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$package='com.magicwach.rdefense_free';$slot=crc32($package)%60;$at=time();
$d->prepare("INSERT INTO games(id,package,platform,availability,title,release_ts,release_basis) VALUES(1,?,'mobile','live','Regression fixture',1794886552,'recorded')")->execute([$package]);
$d->exec('INSERT INTO game_metrics(game_id) VALUES(1)');
$d->prepare("INSERT INTO play_release_search(game_id,worker_slot,region_version,listing_revision,next_region,completed_at) VALUES(1,?,'2026/01','unchanged',225,?)")->execute([$slot,$at-86400]);
$d->beginTransaction();
try{
 $retry=['state'=>'retry','reason'=>'network','checked_at'=>$at-20];
 spy_record_check($d,1,$package,$retry);
 sc_assert(spy_retry_current($d,50,$slot)===[['package'=>$package]],'Completed country scan suppressed preferred-source retry');
 sc_assert(spy_apply_checks($d,[$package=>$retry],50,$slot)['stale']===1&&!spy_retry_current($d,50,$slot)&&count(spy_retry_current($d,51,$slot))===1,'Repeated/cached evidence causes endless same-cycle retry');
 $retry['checked_at']=$at-10;$r=spy_apply_checks($d,[$package=>$retry],50,$slot);
 sc_assert($r['retry']===1&&!spy_retry_current($d,50,$slot)&&count(spy_retry_current($d,51,$slot))===1,'Transient retry not retained for next cycle');
 sc_assert($d->query('SELECT release_basis FROM games WHERE id=1')->fetchColumn()==='recorded','Failed check erased fallback');
 $missing=['state'=>'missing','reason'=>'no_date','checked_at'=>$at-5];spy_apply_checks($d,[$package=>$missing],51,$slot);
 sc_assert(!spy_retry_current($d,52,$slot),'Verified missing date remained retryable');
 $found=['state'=>'found','reason'=>'released','checked_at'=>$at,'release'=>['release_ts'=>1503360000,'release_date'=>'2017-08-22','release_source'=>'appstorespy']];
 $r=spy_apply_checks($d,[$package=>$found],51,$slot);sc_assert($r['found']===1,'Preferred-source success not saved');
 $g=$d->query('SELECT release_ts,release_basis FROM games WHERE id=1')->fetch();sc_assert((int)$g['release_ts']===1503360000&&$g['release_basis']==='store','Date did not replace fallback');
 sc_assert($d->query('SELECT source FROM play_release_sources WHERE game_id=1')->fetchColumn()==='appstorespy','Missing provenance');
 sc_assert(spy_apply_checks($d,[$package=>$retry],52,$slot)['stale']===1,'Stale failure overwrote success');
 sc_assert(spy_apply_checks($d,[$package=>$found],52,$slot)['stale']===1,'Replay changed stored evidence');
 $bad=$retry;$bad['state']='missing';$bad['reason']='network';$rejected=false;try{spy_validate_check($bad);}catch(InvalidArgumentException $e){$rejected=true;}sc_assert($rejected,'Network failure accepted as missing');
 echo json_encode(['ok'=>true,'completed_country_search_does_not_block'=>true,'transient_kept_pending'=>true,'next_cycle_retry'=>true,'missing_is_distinct'=>true,'fallback_preserved'=>true,'preferred_date_applied'=>true,'stale_and_replay_fenced'=>true,'all_changes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
