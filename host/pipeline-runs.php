<?php
declare(strict_types=1);require_once __DIR__.'/pipeline-discovery.php';
function pipeline_run_identity(array $request):array {
 $github=$request['github']??null;$ticket=$request['dispatch_token']??null;
 if(!is_array($github)||!is_string($github['run_id']??null)||!preg_match('/^[1-9][0-9]{0,29}$/D',$github['run_id'])||!is_string($github['sha']??null)||!preg_match('/^[a-f0-9]{40}$/D',$github['sha'])||!is_int($github['attempt']??null)||$github['attempt']<1||$github['attempt']>10000||!is_string($ticket)||!preg_match('/^[a-f0-9]{64}$/D',$ticket))throw new InvalidArgumentException('Invalid run identity');
 return [$github,hash('sha256',$ticket)];
}
/** Called by the host scheduler before dispatch, while it holds its singleton lock. */
function pipeline_register_dispatch(int $cycle,string $provider,string $sha,?string $preparedTicket=null):string {
 if(!preg_match('/^[a-f0-9]{40}$/D',$sha))throw new InvalidArgumentException('Invalid source commit');$d=catalog_v2_db();if($preparedTicket!==null&&!preg_match('/^[a-f0-9]{64}$/D',$preparedTicket))throw new InvalidArgumentException('Invalid prepared ticket');$ticket=$preparedTicket??bin2hex(random_bytes(32));
 return v2_atomic($d,function()use($d,$cycle,$provider,$sha,$ticket){
  $d->query('SELECT id FROM pipeline_control WHERE id=1 FOR UPDATE')->fetchColumn();pipeline_require_active($cycle,$provider);
  $q=$d->prepare('SELECT ticket_hash,expected_sha FROM pipeline_runs WHERE cycle_id=? AND provider=? FOR UPDATE');$q->execute([$cycle,$provider]);$saved=$q->fetch();if($saved&&hash_equals($saved['ticket_hash'],hash('sha256',$ticket))&&$saved['expected_sha']===$sha)return $ticket;
  $d->prepare('INSERT INTO pipeline_runs(cycle_id,provider,ticket_hash,expected_sha,dispatched_at) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE ticket_hash=VALUES(ticket_hash),expected_sha=VALUES(expected_sha),run_id=NULL,run_attempt=0,dispatched_at=VALUES(dispatched_at)')->execute([$cycle,$provider,hash('sha256',$ticket),$sha,time()]);return $ticket;
 });
}
function pipeline_bind_run(array $request):array {
 [$github,$hash]=pipeline_run_identity($request);$cycle=$request['cycle']??null;$provider=$request['provider']??null;if(!is_int($cycle)||!is_string($provider))throw new InvalidArgumentException('Invalid cycle/provider');$d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$cycle,$provider,$github,$hash){
  pipeline_require_active($cycle,$provider);$q=$d->prepare('SELECT * FROM pipeline_runs WHERE cycle_id=? AND provider=? FOR UPDATE');$q->execute([$cycle,$provider]);$r=$q->fetch();
  if(!$r||!hash_equals($r['ticket_hash'],$hash)||$r['expected_sha']!==$github['sha']||($r['run_id']!==null&&$r['run_id']!==$github['run_id'])||$github['attempt']<(int)$r['run_attempt'])throw new InvalidArgumentException('Run is not authorized for this stage');
  $d->prepare('UPDATE pipeline_runs SET run_id=?,run_attempt=? WHERE cycle_id=? AND provider=?')->execute([$github['run_id'],$github['attempt'],$cycle,$provider]);return ['state'=>'bound','cycle'=>$cycle,'provider'=>$provider];
 });
}
function pipeline_authorize_run(array $request,bool $locking=true):void {
 [$github,$hash]=pipeline_run_identity($request);$cycle=$request['cycle']??null;$provider=$request['provider']??null;if(!is_int($cycle)||!is_string($provider))throw new InvalidArgumentException('Invalid cycle/provider');
 if($locking){$q=catalog_v2_db()->prepare('SELECT c.state,x.paused FROM pipeline_control x JOIN pipeline_cycles c ON c.id=x.active_cycle WHERE x.id=1 AND c.id=? LOCK IN SHARE MODE');$q->execute([$cycle]);$control=$q->fetch();if(!$control||(int)$control['paused']||$control['state']!==($provider==='google_play'?'play':($provider==='steam'?'steam':null)))throw new InvalidArgumentException('Provider stage is not active');}else pipeline_require_active($cycle,$provider);
 $q=catalog_v2_db()->prepare('SELECT * FROM pipeline_runs WHERE cycle_id=? AND provider=?'.($locking?' LOCK IN SHARE MODE':''));$q->execute([$cycle,$provider]);$r=$q->fetch();
 if(!$r||!hash_equals($r['ticket_hash'],$hash)||$r['expected_sha']!==$github['sha']||$r['run_id']!==$github['run_id']||(int)$r['run_attempt']!==$github['attempt'])throw new InvalidArgumentException('Stale or unauthorized run');
}
function pipeline_authenticated_request(array $request):array {
 if(($request['schema']??null)!==2)throw new InvalidArgumentException('Invalid protocol schema');
 if(($request['action']??null)==='bind-run')return pipeline_bind_run($request);
 return v2_atomic(catalog_v2_db(),function()use($request){pipeline_authorize_run($request,false);$result=pipeline_request($request);pipeline_authorize_run($request,true);return $result;});
}

/** Controller-only: recheck the polled GitHub identity under the same stage transition lock. */
function pipeline_advance_observed_run(int $cycle,string $provider,array $observed):array {
 if(!is_string($observed['run_id']??null)||!preg_match('/^[1-9][0-9]{0,29}$/D',$observed['run_id'])||!is_string($observed['sha']??null)||!preg_match('/^[a-f0-9]{40}$/D',$observed['sha'])||!is_int($observed['attempt']??null)||$observed['attempt']<1||!is_string($observed['dispatch_key']??null)||!preg_match('/^[a-f0-9]{12}$/D',$observed['dispatch_key']))throw new InvalidArgumentException('Invalid observed run');
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$cycle,$provider,$observed){
  $control=$d->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();
  if(!$control||(int)$control['paused'])return ['state'=>'paused','advanced'=>false];
  if((int)$control['active_cycle']!==$cycle)return ['state'=>'run_changed','advanced'=>false];
  $q=$d->prepare('SELECT expected_sha,run_id,run_attempt,LEFT(ticket_hash,12) dispatch_key FROM pipeline_runs WHERE cycle_id=? AND provider=? FOR UPDATE');$q->execute([$cycle,$provider]);$r=$q->fetch();
  if(!$r||$r['expected_sha']!==$observed['sha']||$r['run_id']!==$observed['run_id']||(int)$r['run_attempt']!==$observed['attempt']||!hash_equals($r['dispatch_key'],$observed['dispatch_key']))return ['state'=>'run_changed','advanced'=>false];
  return pipeline_advance_provider($cycle,$provider);
 });
}
