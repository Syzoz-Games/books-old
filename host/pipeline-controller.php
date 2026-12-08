<?php
declare(strict_types=1);if(PHP_SAPI!=='cli')exit(1);require __DIR__.'/pipeline-protocol.php';require __DIR__.'/pipeline-index.php';
try{
 $request=json_decode(stream_get_contents(STDIN,65537),true,32,JSON_THROW_ON_ERROR);if(!is_array($request))throw new InvalidArgumentException('Invalid controller request');$action=$request['action']??null;$d=catalog_v2_db();
 switch($action){
 case 'status':
  $out=$d->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1')->fetch();if($out['active_cycle']!==null){$id=(int)$out['active_cycle'];$q=$d->prepare('SELECT id,state,created_at FROM pipeline_cycles WHERE id=?');$q->execute([$id]);$out['cycle']=$q->fetch();$provider=$out['cycle']['state']==='play'?'google_play':($out['cycle']['state']==='steam'?'steam':null);if($provider){$out['provider']=$provider;$out['progress']=pipeline_stage_status($id,$provider);$q=$d->prepare('SELECT expected_sha,run_id,run_attempt,dispatched_at,LEFT(ticket_hash,12) dispatch_key FROM pipeline_runs WHERE cycle_id=? AND provider=?');$q->execute([$id,$provider]);$out['run']=$q->fetch()?:null;}}break;
 case 'start':$out=pipeline_start_cycle();break;
 case 'supersede-paused':
  if(!is_int($request['cycle']??null))throw new InvalidArgumentException('Missing expected cycle');
  require_once __DIR__.'/pipeline-control-state.php';
  $out=pipeline_supersede_paused_cycle($d,$request['cycle']);break;
 case 'dispatch-ticket':
  if(!is_int($request['cycle']??null)||!is_string($request['provider']??null)||!is_string($request['sha']??null))throw new InvalidArgumentException('Invalid dispatch');$ticket=pipeline_register_dispatch($request['cycle'],$request['provider'],$request['sha'],$request['ticket']??null);$out=['ticket'=>$ticket,'dispatch_key'=>substr(hash('sha256',$ticket),0,12)];break;
 case 'reject-dispatch':
  if(!is_int($request['cycle']??null)||!is_string($request['provider']??null)||!is_string($request['dispatch_key']??null))throw new InvalidArgumentException('Invalid dispatch rejection');
  $q=$d->prepare('DELETE FROM pipeline_runs WHERE cycle_id=? AND provider=? AND LEFT(ticket_hash,12)=? AND run_id IS NULL');$q->execute([$request['cycle'],$request['provider'],$request['dispatch_key']]);$out=['revoked'=>$q->rowCount()>0];break;
 case 'attach-run':
  if(!is_int($request['cycle']??null)||!is_string($request['provider']??null)||!is_string($request['run_id']??null)||!preg_match('/^[1-9][0-9]{0,29}$/D',$request['run_id'])||!is_string($request['dispatch_key']??null))throw new InvalidArgumentException('Invalid run attachment');
  $q=$d->prepare('UPDATE pipeline_runs SET run_id=? WHERE cycle_id=? AND provider=? AND LEFT(ticket_hash,12)=? AND (run_id IS NULL OR run_id=?)');$q->execute([$request['run_id'],$request['cycle'],$request['provider'],$request['dispatch_key'],$request['run_id']]);$q=$d->prepare('SELECT run_id FROM pipeline_runs WHERE cycle_id=? AND provider=? AND LEFT(ticket_hash,12)=?');$q->execute([$request['cycle'],$request['provider'],$request['dispatch_key']]);$out=['attached'=>$q->fetchColumn()===$request['run_id']];break;
 case 'advance':
  if(!is_int($request['cycle']??null)||!is_string($request['provider']??null)||!is_array($request['observed']??null))throw new InvalidArgumentException('Invalid observed transition');$out=pipeline_advance_observed_run($request['cycle'],$request['provider'],$request['observed']);break;
 case 'index':$out=pipeline_index_step($request['cycle']);if($out['state']==='ready')$out['completion']=pipeline_finish_index($request['cycle']);break;
 default:throw new InvalidArgumentException('Unknown controller operation');
 }
 echo json_encode($out,JSON_THROW_ON_ERROR),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage().PHP_EOL);exit(1);}
