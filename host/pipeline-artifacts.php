<?php
declare(strict_types=1);
require_once __DIR__.'/pipeline-protocol.php';

/** Host-only operational metadata. No public upload endpoint or extra DB users. */
function pipeline_artifact_schema(PDO $d):void {
 static $initialized=null;
 if($initialized===null)$initialized=new WeakMap();
 if(isset($initialized[$d]))return;
 // MySQL DDL implicitly commits, including CREATE TABLE IF NOT EXISTS.
 // Initialize once before transactions; repeated calls must be harmless.
 if($d->inTransaction())throw new LogicException('Initialize artifact schema before starting a transaction');
 $d->exec("CREATE TABLE IF NOT EXISTS pipeline_artifact_slots (
  cycle_id BIGINT UNSIGNED NOT NULL, provider VARCHAR(16) NOT NULL, slot TINYINT UNSIGNED NOT NULL,
  input_hash CHAR(64) NULL, artifact_id BIGINT UNSIGNED NULL, result_hash CHAR(64) NULL,
  applied_seq BIGINT UNSIGNED NOT NULL DEFAULT 0, applied_offset BIGINT UNSIGNED NOT NULL DEFAULT 0,
  state VARCHAR(16) NOT NULL DEFAULT 'pending',
  updated_at BIGINT UNSIGNED NOT NULL, PRIMARY KEY(cycle_id,provider,slot)
 ) ENGINE=InnoDB");
 if(!$d->query("SHOW COLUMNS FROM pipeline_artifact_slots LIKE 'applied_offset'")->fetch())
  $d->exec('ALTER TABLE pipeline_artifact_slots ADD COLUMN applied_offset BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER applied_seq');
 $initialized[$d]=true;
}

/** Allocate the finite refresh snapshot once, in bounded transactions.
 * Runners never reclaim one another's assignments. Expiry is irrelevant to the
 * artifact importer; the existing fenced commit still verifies batch + token.
 */
function pipeline_artifact_allocate(int $cycle,string $provider):void {
 $d=catalog_v2_db();$platform=pipeline_provider($provider);
 while(true){
  $done=v2_atomic($d,function()use($d,$cycle,$provider,$platform){
   $d->query('SELECT id FROM pipeline_control WHERE id=1 FOR UPDATE')->fetchColumn();
   pipeline_require_active($cycle,$provider);
   $q=$d->prepare('SELECT * FROM pipeline_stages WHERE cycle_id=? AND provider=? FOR UPDATE');
   $q->execute([$cycle,$provider]);$stage=$q->fetch();if(!$stage)throw new RuntimeException('Missing stage');
   if((int)$stage['scan_done'])return true;
   $q=$d->prepare('SELECT id FROM games WHERE platform=? AND id>? AND id<=? ORDER BY id LIMIT 5000');
   $q->execute([$platform,$stage['cursor_id'],$stage['max_game_id']]);$ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
   if(!$ids){$d->prepare('UPDATE pipeline_stages SET scan_done=1 WHERE cycle_id=? AND provider=?')->execute([$cycle,$provider]);return true;}
   $insert=$d->prepare('INSERT INTO pipeline_batches(cycle_id,provider,game_ids,lease_token,lease_until) VALUES(?,?,?,?,?)');
   foreach(array_chunk($ids,50) as $chunk)$insert->execute([$cycle,$provider,json_encode($chunk,JSON_THROW_ON_ERROR),bin2hex(random_bytes(32)),time()+1800]);
   $d->prepare('UPDATE pipeline_stages SET cursor_id=? WHERE cycle_id=? AND provider=?')->execute([end($ids),$cycle,$provider]);
   return false;
  });
  if($done)return;
 }
}

/** Register a completed immutable snapshot. A crash can leave any subset of
 * SQL registrations, but the durable manifest makes every retry identical. */
function pipeline_artifact_register_snapshot(int $cycle,string $provider,string $directory,array $manifest):array {
 if(($manifest['cycle']??null)!==$cycle||($manifest['provider']??null)!==$provider||($manifest['workers']??null)!==60||!is_array($manifest['files']??null)||count($manifest['files'])!==61)throw new RuntimeException('Invalid durable snapshot manifest');
 $names=['known.jsonl'];for($slot=0;$slot<60;$slot++)$names[]='slot-'.$slot.'.json';
 foreach($names as $name){$hash=$manifest['files'][$name]??null;$path=$directory.'/'.$name;
  if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!is_file($path)||is_link($path)||!hash_equals($hash,hash_file('sha256',$path)))throw new RuntimeException('Durable snapshot file changed');
 }
 $d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$cycle,$provider,$manifest){
  $d->query('SELECT id FROM pipeline_control WHERE id=1 FOR UPDATE')->fetchColumn();pipeline_require_active($cycle,$provider);
  for($slot=0;$slot<60;$slot++){
   $hash=$manifest['files']['slot-'.$slot.'.json'];
   $q=$d->prepare('SELECT input_hash FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? AND slot=? FOR UPDATE');$q->execute([$cycle,$provider,$slot]);$old=$q->fetchColumn();
   if($old!==false&&($old===null||!hash_equals($old,$hash)))throw new RuntimeException('Assignment changed after export');
   $d->prepare('INSERT IGNORE INTO pipeline_artifact_slots(cycle_id,provider,slot,input_hash,updated_at) VALUES(?,?,?,?,?)')->execute([$cycle,$provider,$slot,$hash,time()]);
  }
  return $manifest;
 });
}

/** Export immutable assignments outside the webroot; bounded memory/keyset reads. */
function pipeline_artifact_export(int $cycle,string $provider,string $directory):array {
 $d=catalog_v2_db();pipeline_require_active($cycle,$provider);pipeline_artifact_schema($d);
 if(!is_dir($directory)&&!mkdir($directory,0700,true))throw new RuntimeException('Cannot create export directory');
 chmod($directory,0700);
 $manifestPath=$directory.'/snapshot.json';
 if(is_file($manifestPath))return pipeline_artifact_register_snapshot($cycle,$provider,$directory,json_decode(file_get_contents($manifestPath),true,512,JSON_THROW_ON_ERROR));
 // Never overwrite a previously registered input if its manifest was lost.
 $q=$d->prepare('SELECT COUNT(*) FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? AND slot<60');$q->execute([$cycle,$provider]);
 if((int)$q->fetchColumn()!==0)throw new RuntimeException('Registered snapshot manifest missing; preserve existing input files');
 $marketCutoff=time()-21600;
 pipeline_artifact_allocate($cycle,$provider);
 $handles=[];$first=array_fill(0,60,true);
 try{
  for($slot=0;$slot<60;$slot++){
   $path=$directory.'/slot-'.$slot.'.json';$handles[$slot]=fopen($path.'.partial','wb');
   if(!$handles[$slot])throw new RuntimeException('Cannot open assignment');chmod($path.'.partial',0600);
   fwrite($handles[$slot],'{"cycle":'.$cycle.',"provider":'.json_encode($provider).',"slot":'.$slot.',"claims":[');
  }
  $cursor=0;
  while(true){
   $q=$d->prepare('SELECT id,game_ids,lease_token,lease_until FROM pipeline_batches WHERE cycle_id=? AND provider=? AND id>? ORDER BY id LIMIT 100');
   $q->execute([$cycle,$provider,$cursor]);$batches=$q->fetchAll();if(!$batches)break;
   $ids=[];foreach($batches as $b)$ids=array_merge($ids,json_decode($b['game_ids'],true,512,JSON_THROW_ON_ERROR));
   $marks=implode(',',array_fill(0,count($ids),'?'));
   $q=$d->prepare("SELECT id,package,availability,country_availability FROM games WHERE id IN ($marks) ORDER BY id");$q->execute($ids);$games=[];
   foreach($q as $game){$game['id']=(int)$game['id'];if($game['country_availability']!==null){$game['country_availability']=json_decode($game['country_availability'],true);if(!is_array($game['country_availability']))unset($game['country_availability']);}else unset($game['country_availability']);$games[$game['id']]=$game;}
   if($provider==='google_play'){
    $q=$d->prepare("SELECT game_id,market_code FROM game_market_ratings WHERE game_id IN ($marks) AND market_code<>'US' AND (checked_at IS NULL OR checked_at<=?) ORDER BY game_id,market_code");
    $q->execute([...$ids,$marketCutoff]);foreach($q as $r)$games[(int)$r['game_id']]['market_codes'][]=$r['market_code'];
   }
   foreach($batches as $b){
    $cursor=(int)$b['id'];$slot=$cursor%60;$assigned=[];
    foreach(json_decode($b['game_ids'],true,512,JSON_THROW_ON_ERROR) as $id){if(!isset($games[$id]))throw new RuntimeException('Export game disappeared');$assigned[]=$games[$id];}
    $claim=['state'=>'claimed','cycle'=>$cycle,'provider'=>$provider,'batch'=>$cursor,'lease_token'=>$b['lease_token'],'lease_until'=>(int)$b['lease_until'],'games'=>$assigned];
    fwrite($handles[$slot],($first[$slot]?'':',').json_encode($claim,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));$first[$slot]=false;
   }
  }
  $knownPath=$directory.'/known.jsonl';$known=fopen($knownPath.'.partial','wb');if(!$known)throw new RuntimeException('Cannot export known identities');chmod($knownPath.'.partial',0600);
  try{
   $cursor=0;$platform=pipeline_provider($provider);
   while(true){$q=$d->prepare('SELECT id,package FROM games WHERE platform=? AND id>? ORDER BY id LIMIT 5000');$q->execute([$platform,$cursor]);$rows=$q->fetchAll();if(!$rows)break;
    foreach($rows as $r){$cursor=(int)$r['id'];fwrite($known,json_encode($r['package'],JSON_THROW_ON_ERROR)."\n");}
   }
   fflush($known);fsync($known);
  }finally{fclose($known);}
  rename($knownPath.'.partial',$knownPath);$knownHash=hash_file('sha256',$knownPath);$files=[];
  for($slot=0;$slot<60;$slot++){
   $q=$d->prepare('SELECT package,evidence FROM pipeline_discovery_issues WHERE provider=? AND retry_slot=? AND last_cycle<? ORDER BY package');$q->execute([$provider,$slot,$cycle]);
   $retryRows=$q->fetchAll(PDO::FETCH_ASSOC);$checks=[];foreach($retryRows as $retry){$e=json_decode($retry['evidence']??'',true);if(is_array($e['country_availability']??null))$checks[]=['package'=>$retry['package'],'country_availability'=>$e['country_availability']];}
   fwrite($handles[$slot],'],"known_sha256":'.json_encode($knownHash).',"retries":'.json_encode(array_column($retryRows,'package'),JSON_THROW_ON_ERROR).',"discovery_country_checks":'.json_encode($checks,JSON_THROW_ON_ERROR).'}');
   fflush($handles[$slot]);fsync($handles[$slot]);fclose($handles[$slot]);unset($handles[$slot]);
   $path=$directory.'/slot-'.$slot.'.json';rename($path.'.partial',$path);$hash=hash_file('sha256',$path);
   $files['slot-'.$slot.'.json']=$hash;
  }
  $files['known.jsonl']=$knownHash;
  $manifest=['cycle'=>$cycle,'provider'=>$provider,'workers'=>60,'files'=>$files];
  $handle=fopen($manifestPath.'.partial','wb');if(!$handle)throw new RuntimeException('Cannot save durable snapshot manifest');
  try{$wire=json_encode($manifest,JSON_THROW_ON_ERROR);if(fwrite($handle,$wire)!==strlen($wire)||!fflush($handle)||!fsync($handle))throw new RuntimeException('Cannot flush durable snapshot manifest');}finally{fclose($handle);}
  if(!rename($manifestPath.'.partial',$manifestPath))throw new RuntimeException('Cannot publish durable snapshot manifest');
  $directoryHandle=fopen($directory,'r');if(!$directoryHandle)throw new RuntimeException('Cannot open snapshot directory for durability');
  try{if(!fsync($directoryHandle))throw new RuntimeException('Cannot flush snapshot directory');}finally{fclose($directoryHandle);}
  return pipeline_artifact_register_snapshot($cycle,$provider,$directory,$manifest);
 }finally{foreach($handles as $handle)fclose($handle);}
}

/** An authenticated GitHub artifact is only a delivery envelope. All catalog
 * changes still pass the normal identity, coverage and freshness validators.
 * The cursor and canonical changes commit together, so a crash is replay-safe.
 */
function pipeline_artifact_import(int $cycle,string $provider,int $slot,string $inputHash,string $resultHash,string $file,int $commands,int $seconds=40):array {
 if($slot<0||$slot>60||($slot===60&&$provider!=='steam')||$commands<0||$seconds<1||$seconds>240||!preg_match('/^[a-f0-9]{64}$/D',$inputHash)||!preg_match('/^[a-f0-9]{64}$/D',$resultHash))throw new InvalidArgumentException('Invalid artifact identity');
 if(!is_file($file)||is_link($file)||!hash_equals($resultHash,hash_file('sha256',$file)))throw new RuntimeException('Artifact checksum mismatch');
 $d=catalog_v2_db();pipeline_require_active($cycle,$provider);
 $get=$d->prepare('SELECT * FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? AND slot=?');$get->execute([$cycle,$provider,$slot]);$assignment=$get->fetch();
 if(!$assignment||!hash_equals((string)$assignment['input_hash'],$inputHash))throw new RuntimeException('Unknown artifact assignment');
 if($assignment['result_hash']!==null&&!hash_equals($assignment['result_hash'],$resultHash))throw new RuntimeException('Conflicting worker result');
 if($assignment['state']==='done')return ['state'=>'done','applied_seq'=>(int)$assignment['applied_seq']];
 $deadline=microtime(true)+$seconds;$handle=fopen($file,'rb');if(!$handle)throw new RuntimeException('Cannot open artifact');$seq=0;
 try{
  $offset=(int)$assignment['applied_offset'];
  if($offset>0){
   $stat=fstat($handle);
   if($stat===false||$offset>$stat['size']||fseek($handle,$offset-1)!==0||fread($handle,1)!=="\n")throw new RuntimeException('Invalid saved artifact offset');
   $seq=(int)$assignment['applied_seq'];
  }
  // Legacy rows with no byte position can replay once to rebuild it. New
  // imports atomically save the next file position with the catalog writes.
  while(($line=fgets($handle,6004097))!==false){
   $nextOffset=ftell($handle);if($nextOffset===false)throw new RuntimeException('Cannot read artifact position');
   if(!str_ends_with($line,"\n"))throw new RuntimeException('Truncated or oversized artifact command');
   $event=json_decode($line,true,512,JSON_THROW_ON_ERROR);$seq++;
   if(!is_array($event)||($event['seq']??null)!==$seq||!is_array($event['request']??null))throw new RuntimeException('Invalid artifact sequence');
   $p=$event['request'];
   if(($p['schema']??null)!==2||($p['cycle']??null)!==$cycle||($p['provider']??null)!==$provider)throw new RuntimeException('Artifact command identity mismatch');
   $action=$p['action']??null;
   if($slot===60){
    if(!in_array($action,['ranking-resolve','ranking-publish'],true))throw new RuntimeException('Forbidden ranking artifact operation');
   }elseif($action==='submit'){
    if(!is_int($p['batch']??null)||$p['batch']%60!==$slot)throw new RuntimeException('Unassigned refresh result');
   }elseif(in_array($action,['discovery-page','discovery-submit'],true)){
    if(!is_int($p['page']??null)||$p['page']%60!==$slot)throw new RuntimeException('Unassigned discovery result');
   }elseif($action==='discovery-retry-submit'){
    if(($p['slot']??null)!==$slot)throw new RuntimeException('Unassigned retry result');
   }else throw new RuntimeException('Forbidden artifact operation');
   if($seq<=(int)$assignment['applied_seq'])continue;
   $receipt=v2_atomic($d,function()use($d,$cycle,$provider,$slot,$inputHash,$resultHash,$seq,$p,$nextOffset){
    $d->query('SELECT id FROM pipeline_control WHERE id=1 FOR UPDATE')->fetchColumn();pipeline_require_active($cycle,$provider);
    $q=$d->prepare('SELECT * FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? AND slot=? FOR UPDATE');$q->execute([$cycle,$provider,$slot]);$current=$q->fetch();
    if(!$current||!hash_equals((string)$current['input_hash'],$inputHash)||($current['result_hash']!==null&&!hash_equals($current['result_hash'],$resultHash)))throw new RuntimeException('Artifact changed during import');
    if((int)$current['applied_seq']>=$seq)return ['state'=>'replayed'];
    if((int)$current['applied_seq']!==$seq-1)throw new RuntimeException('Artifact cursor gap');
    $reply=pipeline_request($p);
    // Another discovery slot can legitimately resolve an issue before its
    // retry arrives. Canonical supersession is verified by the database.
    $d->prepare("UPDATE pipeline_artifact_slots SET result_hash=?,applied_seq=?,applied_offset=?,state='applying',updated_at=? WHERE cycle_id=? AND provider=? AND slot=?")
      ->execute([$resultHash,$seq,$nextOffset,time(),$cycle,$provider,$slot]);
    return $reply;
   });
   if(microtime(true)>=$deadline)return ['state'=>'applying','applied_seq'=>$seq,'commands'=>$commands];
  }
  if(!feof($handle)||$seq!==$commands)throw new RuntimeException('Incomplete artifact stream');
 }finally{fclose($handle);}
 return v2_atomic($d,function()use($d,$cycle,$provider,$slot,$inputHash,$resultHash,$seq){
  $d->query('SELECT id FROM pipeline_control WHERE id=1 FOR UPDATE')->fetchColumn();pipeline_require_active($cycle,$provider);
  if($slot<60){
  $q=$d->prepare("SELECT COUNT(*) FROM pipeline_batches WHERE cycle_id=? AND provider=? AND MOD(id,60)=? AND state<>'done'");$q->execute([$cycle,$provider,$slot]);
  if((int)$q->fetchColumn()!==0)throw new RuntimeException('Artifact omitted refresh assignments');
  $q=$d->prepare('SELECT page_count FROM pipeline_discovery_plans WHERE cycle_id=? AND provider=?');$q->execute([$cycle,$provider]);$total=$q->fetchColumn();
  if($total===false)throw new RuntimeException('Discovery plan missing');$expected=(int)$total<=$slot?0:intdiv((int)$total-1-$slot,60)+1;
  $q=$d->prepare('SELECT COUNT(*) FROM pipeline_discovery_pages WHERE cycle_id=? AND provider=? AND MOD(page_number,60)=? AND processed=total_items');$q->execute([$cycle,$provider,$slot]);
  if((int)$q->fetchColumn()!==$expected)throw new RuntimeException('Artifact omitted discovery assignments');
  $q=$d->prepare('SELECT COUNT(*) FROM pipeline_discovery_issues WHERE provider=? AND retry_slot=? AND last_cycle<?');$q->execute([$provider,$slot,$cycle]);
  if((int)$q->fetchColumn()!==0)throw new RuntimeException('Artifact omitted discovery retries');
  }else{
   $q=$d->prepare('SELECT rankings_done FROM pipeline_stages WHERE cycle_id=? AND provider=?');$q->execute([$cycle,$provider]);
   if((int)$q->fetchColumn()!==1)throw new RuntimeException('Artifact omitted ranking lists');
  }
  $q=$d->prepare('SELECT input_hash,result_hash,applied_seq FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? AND slot=? FOR UPDATE');$q->execute([$cycle,$provider,$slot]);$row=$q->fetch();
  if(!$row||!hash_equals((string)$row['input_hash'],$inputHash)||(int)$row['applied_seq']!==$seq||($row['result_hash']!==null&&!hash_equals($row['result_hash'],$resultHash)))throw new RuntimeException('Artifact completion mismatch');
  $d->prepare("UPDATE pipeline_artifact_slots SET result_hash=?,state='done',updated_at=? WHERE cycle_id=? AND provider=? AND slot=?")->execute([$resultHash,time(),$cycle,$provider,$slot]);
  return ['state'=>'done','applied_seq'=>$seq];
 });
}
