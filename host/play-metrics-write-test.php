<?php
declare(strict_types=1);
require __DIR__.'/mobile-metrics-update.php';
$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
foreach(['games','game_metrics'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];
 $ddl=preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1);
 $ddl=implode("\n",array_filter(explode("\n",$ddl),fn($line)=>!str_starts_with(ltrim($line),'CONSTRAINT ')));
 $d->exec(str_replace(",\n)","\n)",$ddl));
}
function metrics_check(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
$d->beginTransaction();
try{
 $at=time()-100;
 $d->exec("INSERT INTO games(id,package,platform,title) VALUES(1,'com.test.metrics','mobile','Metrics fixture')");
 $d->exec("INSERT INTO game_metrics(game_id,installs,installs_max,installs_estimated,rating,rating_count,rating_scope) VALUES(1,10,50,1,4.5,20,'global')");
 $read=static fn()=>[$d->query('SELECT * FROM games WHERE id=1')->fetch(PDO::FETCH_ASSOC),$d->query('SELECT * FROM game_metrics WHERE game_id=1')->fetch(PDO::FETCH_ASSOC)];
 $updates=static fn()=>(int)$d->query("SHOW SESSION STATUS LIKE 'Com_update'")->fetch(PDO::FETCH_NUM)[1];
 $before=$updates();
 $patch=['checked_at'=>$at,'install_count'=>25,'rating'=>4.2,'rating_count'=>30,'release_ts'=>1500000000,'availability'=>'live'];
 $receipt=v2_update_play_metrics(1,$patch);$writes=$updates()-$before;
 [$g,$m]=$read();
 metrics_check($receipt['applied']===['install_count','rating_count','rating','release_ts','availability'],'Changed applied receipt order');
 metrics_check((int)$m['installs']===25&&(int)$m['rating_count']===30&&abs((float)$m['rating']-4.2)<0.00001,'Full metrics patch not saved');
 metrics_check($m['installs_max']===null&&(int)$m['installs_estimated']===0&&$m['rating_scope']==='US'&&$m['rating_markets']===null,'Measurement provenance not replaced');
 metrics_check((int)$g['store_release_ts']===1500000000&&$g['release_basis']==='store'&&$g['availability']==='live','Game observations not saved');
 metrics_check($writes===2,'Full metrics patch must use two row updates');
 $saved=$read();$before=$updates();$repeat=v2_update_play_metrics(1,$patch);
 metrics_check($repeat['applied']===[]&&$read()===$saved&&$updates()===$before,'Equal-clock replay wrote or changed values');
 $d->exec('UPDATE game_metrics SET rating_checked_at='.($at+20).',rating_count_checked_at='.($at-20));
 $mixed=v2_update_play_metrics(1,['checked_at'=>$at+10,'install_count'=>0,'rating'=>2,'rating_count'=>40]);[$g,$m]=$read();
 metrics_check($mixed===['applied'=>['install_count','rating_count'],'skipped'=>['rating']]&&(int)$m['installs']===0&&(int)$m['rating_count']===40&&abs((float)$m['rating']-4.2)<0.00001,'Independent clocks or exact zero changed');
 $before=$read();$blockedZero=v2_update_play_metrics(1,['checked_at'=>$at+15,'rating_count'=>0]);
 metrics_check($blockedZero===['applied'=>[],'skipped'=>['rating_count']]&&$read()===$before,'Stale zero count cleared a newer score');
 v2_update_play_metrics(1,['checked_at'=>$at+30,'rating_count'=>0]);[$g,$m]=$read();
 metrics_check($m['rating']===null&&(int)$m['rating_count']===0&&(int)$m['rating_checked_at']===$at+30&&(int)$m['rating_count_checked_at']===$at+30,'Fresh zero count failed to clear score atomically');
 $before=$read();v2_update_play_metrics(1,['checked_at'=>$at+40,'install_count'=>null,'rating'=>null,'rating_count'=>null,'release_ts'=>null]);
 metrics_check($read()===$before,'Null observation erased saved values');
 v2_update_play_metrics(1,['checked_at'=>$at+40,'release_ts'=>1600000000]);[$g,$m]=$read();
 metrics_check((int)$g['store_release_ts']===1500000000&&(int)$g['store_release_checked_at']===$at+40,'Later region replaced earlier release');
 $before=$read();v2_update_play_metrics(1,['checked_at'=>$at+50,'availability'=>'removed','install_count'=>999,'rating'=>5,'rating_count'=>999,'release_ts'=>1400000000]);[$g,$m]=$read();
 metrics_check($g['availability']==='removed'&&(int)$g['store_release_ts']===1500000000&&(int)$m['installs']===(int)$before[1]['installs']&&$m['rating']===null&&(int)$m['rating_count']===0,'Removal changed measurements');
 $saved=$read();$rejected=false;try{v2_update_play_metrics(1,['checked_at'=>$at+60,'rating'=>4,'rating_count'=>0]);}catch(InvalidArgumentException $e){$rejected=true;}
 metrics_check($rejected&&$read()===$saved,'Invalid contradictory rating mutated data');
 echo json_encode(['ok'=>true,'full_patch_updates'=>$writes,'independent_clocks'=>true,'replay_unchanged'=>true,'zero_and_null_semantics'=>true,'earliest_release_preserved'=>true,'removal_preserves_metrics'=>true,'temporary_tables_only'=>true]),PHP_EOL;
}finally{$d->rollBack();}
