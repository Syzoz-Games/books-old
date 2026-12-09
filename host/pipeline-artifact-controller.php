<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/pipeline-artifacts.php';
require __DIR__.'/artifact-receipts.php';
try{
 $r=json_decode(stream_get_contents(STDIN,1000001),true,64,JSON_THROW_ON_ERROR);
 if(!is_array($r))throw new InvalidArgumentException('Invalid controller request');
 $d=catalog_v2_db();pipeline_artifact_schema($d);pipeline_artifact_receipt_schema($d);$action=$r['action']??null;
 $cycle=$r['cycle']??null;$provider=$r['provider']??null;
 if(!is_int($cycle)||$cycle<1||!is_string($provider))throw new InvalidArgumentException('Missing cycle/provider');
 pipeline_provider($provider);
 switch($action){
 case 'receipts':
  if(!is_array($r['artifacts']??null)||!is_int($r['checked_at']??null))throw new InvalidArgumentException('Invalid receipt scan');
  $out=pipeline_artifact_record_scan($d,$cycle,$provider,$r['artifacts'],$r['checked_at']);break;
 case 'retired':
  // Cleanup is allowed only after the canonical cycle has advanced past this
  // provider. A completed GitHub job alone never authorizes deletion.
  $q=$d->prepare('SELECT state FROM pipeline_cycles WHERE id=?');$q->execute([$cycle]);$state=$q->fetchColumn();
  $out=['retired'=>in_array($state,$provider==='google_play'?['steam','index','done']:['index','done'],true)];
  if($out['retired']){
   $q=$d->prepare('SELECT run_id,expected_sha FROM pipeline_runs WHERE cycle_id=? AND provider=?');$q->execute([$cycle,$provider]);$owner=$q->fetch();
   $out['runs']=$owner&&$owner['run_id']!==null?[['run_id'=>$owner['run_id'],'sha'=>$owner['expected_sha'],'path'=>'.github/workflows/catalog-artifact-'.$provider.'.yml']]:[];
  }break;
 case 'export':
  if(!is_string($r['directory']??null))throw new InvalidArgumentException('Missing export directory');
  $out=pipeline_artifact_export($cycle,$provider,$r['directory']);break;
 case 'plan':
  if(!is_array($r['manifest']??null)||!is_string($r['plan_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$r['plan_hash']))throw new InvalidArgumentException('Invalid artifact plan');
  $out=pipeline_discovery_plan($cycle,$provider,$r['manifest']);
  if($provider==='steam'){
   $q=$d->prepare('SELECT input_hash FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? AND slot=60');$q->execute([$cycle,$provider]);$old=$q->fetchColumn();
   if($old!==false&&!hash_equals((string)$old,$r['plan_hash']))throw new RuntimeException('Ranking plan changed');
   $d->prepare('INSERT IGNORE INTO pipeline_artifact_slots(cycle_id,provider,slot,input_hash,updated_at) VALUES(?,?,60,?,?)')->execute([$cycle,$provider,$r['plan_hash'],time()]);
  }break;
 case 'observe':
  $g=$r['observed']??null;
  if(!is_array($g)||!is_string($g['run_id']??null)||!preg_match('/^[1-9][0-9]*$/D',$g['run_id'])||!is_string($g['sha']??null)||!preg_match('/^[a-f0-9]{40}$/D',$g['sha'])||!is_int($g['attempt']??null)||$g['attempt']<1)throw new InvalidArgumentException('Invalid observed run');
  pipeline_require_active($cycle,$provider);
  $d->prepare('UPDATE pipeline_runs SET run_attempt=? WHERE cycle_id=? AND provider=? AND run_id=? AND expected_sha=? AND run_attempt<=?')->execute([$g['attempt'],$cycle,$provider,$g['run_id'],$g['sha'],$g['attempt']]);
  $q=$d->prepare('SELECT run_id,expected_sha,run_attempt FROM pipeline_runs WHERE cycle_id=? AND provider=?');$q->execute([$cycle,$provider]);$row=$q->fetch();
  if(!$row||$row['run_id']!==$g['run_id']||$row['expected_sha']!==$g['sha']||(int)$row['run_attempt']!==$g['attempt'])throw new RuntimeException('Observed run does not own stage');
  $out=['state'=>'observed'];break;
 case 'slots':
  $q=$d->prepare('SELECT slot,state,input_hash,result_hash,applied_seq,updated_at FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? ORDER BY slot');$q->execute([$cycle,$provider]);$out=['slots'=>$q->fetchAll()];break;
 case 'import':
  foreach(['slot','commands'] as $key)if(!is_int($r[$key]??null))throw new InvalidArgumentException('Invalid import count');
  foreach(['input_hash','result_hash','file'] as $key)if(!is_string($r[$key]??null))throw new InvalidArgumentException('Invalid import path/hash');
  $out=pipeline_artifact_import($cycle,$provider,$r['slot'],$r['input_hash'],$r['result_hash'],$r['file'],$r['commands'],$r['seconds']??40);break;
 case 'finish':
  pipeline_require_active($cycle,$provider);
  $q=$d->prepare("SELECT COUNT(*) FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? AND state='done'");$q->execute([$cycle,$provider]);$done=(int)$q->fetchColumn();
  if($done!==($provider==='steam'?61:60)){$out=['state'=>'pending','applied_slots'=>$done];break;}
  $out=pipeline_finish_discovery($cycle,$provider);
  if($out['state']==='done')$out['status']=pipeline_stage_status($cycle,$provider);break;
 default:throw new InvalidArgumentException('Unknown artifact operation');
 }
 echo json_encode($out,JSON_THROW_ON_ERROR),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage().PHP_EOL);exit(1);}
