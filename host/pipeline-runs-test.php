<?php
declare(strict_types=1);require __DIR__.'/pipeline-protocol.php';
function run_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function run_reject(Closure $f):void{try{$f();throw new LogicException('Unauthorized run accepted');}catch(InvalidArgumentException $expected){}}
$d=catalog_v2_db();$d->beginTransaction();
try{
 $r=$d->query('SELECT active_cycle FROM pipeline_control WHERE id=1 FOR UPDATE')->fetchColumn();run_check($r===null,'Active production cycle');$d->exec('UPDATE pipeline_control SET paused=0 WHERE id=1');$cycle=(int)pipeline_start_cycle()['id'];$sha=str_repeat('a',40);$ticket=pipeline_register_dispatch($cycle,'google_play',$sha);
 $request=['schema'=>2,'action'=>'bind-run','cycle'=>$cycle,'provider'=>'google_play','dispatch_token'=>$ticket,'github'=>['run_id'=>'123456','sha'=>$sha,'attempt'=>1]];
 run_check(pipeline_authenticated_request($request)['state']==='bound','Bind failed');run_check(pipeline_register_dispatch($cycle,'google_play',$sha,$ticket)===$ticket,'Prepared ticket replay changed');$q=$d->prepare('SELECT run_id,run_attempt FROM pipeline_runs WHERE cycle_id=? AND provider=?');$q->execute([$cycle,'google_play']);$bound=$q->fetch();run_check($bound['run_id']==='123456'&&(int)$bound['run_attempt']===1,'Prepared ticket replay reset bound run');$request['action']='status';pipeline_authenticated_request($request);
 $wrong=$request;$wrong['github']['run_id']='654321';run_reject(fn()=>pipeline_authenticated_request($wrong));$wrong=$request;$wrong['github']['sha']=str_repeat('b',40);run_reject(fn()=>pipeline_authenticated_request($wrong));
 $next=$request;$next['action']='bind-run';$next['github']['attempt']=2;pipeline_authenticated_request($next);run_reject(fn()=>pipeline_authenticated_request($request));
 $observed=['run_id'=>'123456','sha'=>$sha,'attempt'=>1,'dispatch_key'=>substr(hash('sha256',$ticket),0,12)];
 run_check(pipeline_advance_observed_run($cycle,'google_play',$observed)['state']==='run_changed','Stale GitHub attempt advanced stage');
 $observed['attempt']=2;$d->prepare("UPDATE pipeline_stages SET scan_done=1,discovery_done=1 WHERE cycle_id=? AND provider='google_play'")->execute([$cycle]);
 $altered=$observed;$altered['dispatch_key']=str_repeat('b',12);run_check(pipeline_advance_observed_run($cycle,'google_play',$altered)['state']==='run_changed','Wrong ticket identity advanced stage');
 $d->exec('UPDATE pipeline_control SET paused=1 WHERE id=1');run_check(pipeline_advance_observed_run($cycle,'google_play',$observed)['state']==='paused','Paused stage advanced');$d->exec('UPDATE pipeline_control SET paused=0 WHERE id=1');
 $next['action']='status';pipeline_authenticated_request($next);pipeline_register_dispatch($cycle,'google_play',$sha);run_reject(fn()=>pipeline_authenticated_request($next));run_check(pipeline_advance_observed_run($cycle,'google_play',$observed)['state']==='run_changed','Rotated ticket advanced stage');
 $ticket=pipeline_register_dispatch($cycle,'google_play',$sha);$next['dispatch_token']=$ticket;$next['action']='bind-run';pipeline_authenticated_request($next);$observed['dispatch_key']=substr(hash('sha256',$ticket),0,12);run_check(pipeline_advance_observed_run($cycle,'google_play',$observed)['state']==='steam','Exact polled run failed to advance ready stage');
 echo json_encode(['ok'=>true,'run_binding'=>true,'wrong_run_and_sha_rejected'=>true,'old_attempt_rejected'=>true,'rotated_ticket_rejected'=>true,'prepared_dispatch_idempotent'=>true,'atomic_advance_fencing'=>true,'paused_advance_blocked'=>true]),PHP_EOL;
}finally{$d->rollBack();}
