<?php
declare(strict_types=1);require __DIR__.'/pipeline-cycle.php';
function check_cycle(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();$d->beginTransaction();
try{
 $control=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();check_cycle($control['active_cycle']===null,'Active production cycle prevents test');
 check_cycle(pipeline_start_cycle()['state']==='paused','Pause bypassed');$d->exec('UPDATE pipeline_control SET paused=0 WHERE id=1');
 $cycle=pipeline_start_cycle();$id=(int)$cycle['id'];check_cycle((int)pipeline_start_cycle()['id']===$id,'Duplicate active cycle');
 check_cycle(!pipeline_advance_provider($id,'google_play')['advanced'],'Incomplete scan advanced');
 $a=pipeline_claim($id,'google_play',1);$d->prepare('UPDATE pipeline_stages SET scan_done=1,discovery_done=1 WHERE cycle_id=?')->execute([$id]);
 check_cycle(!pipeline_advance_provider($id,'google_play')['advanced'],'Outstanding batch ignored');
 pipeline_commit_claim($id,'google_play',$a['batch'],$a['lease_token'],[],fn()=>['ok'=>true]);
 check_cycle(pipeline_advance_provider($id,'google_play')['state']==='steam','Play did not advance to Steam');
 $d->prepare("UPDATE pipeline_stages SET scan_done=0 WHERE cycle_id=? AND provider='steam'")->execute([$id]);
 $steam=pipeline_claim($id,'steam',1);check_cycle($steam['state']==='claimed'&&str_starts_with($steam['games'][0]['package'],'steam:'),'Steam platform scan missed saved games');
 pipeline_commit_claim($id,'steam',$steam['batch'],$steam['lease_token'],[],fn()=>['ok'=>true]);
 $d->prepare("UPDATE pipeline_stages SET scan_done=1 WHERE cycle_id=? AND provider='steam'")->execute([$id]);
 check_cycle(!pipeline_advance_provider($id,'steam')['advanced'],'Steam skipped rankings');
 try{pipeline_finish_index($id);throw new LogicException('Index completed before Steam');}catch(RuntimeException $expected){}
 $d->prepare("UPDATE pipeline_stages SET rankings_done=1 WHERE cycle_id=? AND provider='steam'")->execute([$id]);
 check_cycle(!pipeline_advance_provider($id,'steam')['advanced'],'Steam skipped ownership completion');
 $d->prepare("INSERT INTO pipeline_owner_runs(cycle_id,state,completed_at) VALUES(?,'done',?)")->execute([$id,time()]);
 check_cycle(pipeline_advance_provider($id,'steam')['state']==='index','Steam did not advance to index');
 check_cycle((int)pipeline_start_cycle()['id']===$id,'Next cycle started during index');
 try{pipeline_finish_index($id);throw new LogicException('Unverified index accepted');}catch(RuntimeException $expected){}
 $d->prepare("INSERT INTO pipeline_index_runs(cycle_id,captured_at,state,completed_at) VALUES(?,?,'ready',?)")->execute([$id,time(),time()]);
 check_cycle(pipeline_finish_index($id)['state']==='done','Index completion failed');
 check_cycle((int)pipeline_start_cycle()['id']!==$id,'Next cycle could not start');
 echo json_encode(['ok'=>true,'one_cycle'=>true,'pending_batches_block'=>true,'rankings_gate'=>true,'ordered_stages'=>true,'index_gate'=>true,'next_cycle'=>true]),PHP_EOL;
}finally{$d->rollBack();}
