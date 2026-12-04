<?php
declare(strict_types=1);require __DIR__.'/pipeline-protocol.php';require_once __DIR__.'/pipeline-owners.php';
function owner_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();$d->beginTransaction();
try{
 $c=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();owner_check($c['active_cycle']===null,'Active production cycle');
 $d->prepare("INSERT INTO pipeline_cycles(state,created_at) VALUES('steam',?)")->execute([time()]);$cycle=(int)$d->lastInsertId();$d->prepare('UPDATE pipeline_control SET active_cycle=?,paused=0 WHERE id=1')->execute([$cycle]);
 $state=pipeline_owner_state($cycle);owner_check($state['state']==='pending','Fresh lane skipped');
 $d->exec("UPDATE pipeline_source_limits SET next_request_at=0 WHERE source='steamspy_all'");$permit=pipeline_owner_reserve($cycle,0);owner_check($permit['state']==='reserved','Reservation failed');owner_check(pipeline_owner_reserve($cycle,0)['state']==='wait','Source rate limit bypassed');
 $q=$d->query("SELECT g.id,m.rating,m.rating_count FROM games g JOIN game_metrics m ON m.game_id=g.id WHERE g.package='steam:570'");$before=$q->fetch();owner_check((bool)$before,'Fixture missing');$at=$permit['checked_at'];
 $payload=['page'=>0,'checked_at'=>$at,'source_rows'=>2,'invalid_appids'=>[4294967294],'records'=>[['appid'=>570,'installs'=>0,'installs_max'=>100000000,'installs_estimated'=>true,'installs_source'=>'steamspy','installs_checked_at'=>$at]]];
 $result=pipeline_owner_submit($cycle,$payload);owner_check($result['state']==='pending'&&$result['known_rows']===1&&$result['invalid_rows']===1,'Owner outcome audit wrong');owner_check(pipeline_owner_submit($cycle,$payload)===$result,'Receipt replay changed');
 $q=$d->prepare('SELECT rating,rating_count,installs FROM game_metrics WHERE game_id=?');$q->execute([$before['id']]);$after=$q->fetch();owner_check($before['rating']===$after['rating']&&$before['rating_count']===$after['rating_count'],'Ownership overwrote reviews');owner_check((int)$after['installs']===0,'Observed zero lost');
 $bad=$payload;$bad['source_rows']=1;$bad['invalid_appids']=[];$rejected=false;try{pipeline_owner_submit($cycle,$bad);}catch(InvalidArgumentException $e){$rejected=true;}owner_check($rejected,'Conflicting replay accepted');
 // A short nonempty page is not final. Only the following verified empty end page completes.
 $empty=['page'=>1,'checked_at'=>$at,'source_rows'=>0,'records'=>[],'invalid_appids'=>[]];$rejected=false;try{pipeline_owner_submit($cycle,$empty);}catch(InvalidArgumentException $e){$rejected=true;}owner_check($rejected,'Unreserved page accepted');
 $d->exec("UPDATE pipeline_source_limits SET next_request_at=0 WHERE source='steamspy_all'");$permit=pipeline_owner_reserve($cycle,1);
 $repeat=$payload;$repeat['page']=1;$repeat['checked_at']=$permit['checked_at'];$repeat['records'][0]['installs_checked_at']=$permit['checked_at'];$rejected=false;try{pipeline_owner_submit($cycle,$repeat);}catch(InvalidArgumentException $e){$rejected=true;}owner_check($rejected,'Repeated source page accepted');
 $empty['checked_at']=$permit['checked_at'];owner_check(pipeline_owner_submit($cycle,$empty)['state']==='done','End page did not complete');
 $newCycle=function()use($d){$d->prepare("INSERT INTO pipeline_cycles(state,created_at) VALUES('steam',?)")->execute([time()]);$id=(int)$d->lastInsertId();$d->prepare('UPDATE pipeline_control SET active_cycle=? WHERE id=1')->execute([$id]);return $id;};
 $next=$newCycle();owner_check(pipeline_owner_state($next)['state']==='pending','Invalid source estimates suppressed next-cycle retry');
 $d->prepare('UPDATE pipeline_owner_runs SET invalid_rows=0,first_observed_at=? WHERE cycle_id=?')->execute([time()-86401,$cycle]);
 $next=$newCycle();owner_check(pipeline_owner_state($next)['state']==='pending','Old early pages treated as fresh after recent completion');
 $d->prepare('UPDATE pipeline_owner_runs SET first_observed_at=? WHERE cycle_id=?')->execute([time(),$cycle]);
 $next=$newCycle();$cached=pipeline_owner_state($next);owner_check($cached['state']==='done'&&(int)$cached['source_cycle']===$cycle,'Fresh complete daily source not reused');
 echo json_encode(['ok'=>true,'rate_limit'=>true,'canonical_update'=>true,'zero_preserved'=>true,'ratings_unchanged'=>true,'exact_replay'=>true,'daily_reuse'=>true,'partial_and_stale_retry'=>true,'reservation_bound'=>true,'short_page_continues'=>true,'duplicate_page_rejected'=>true,'rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
