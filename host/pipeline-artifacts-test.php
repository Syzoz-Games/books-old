<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/pipeline-artifacts.php';
function artifact_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();
artifact_check($d->query('SELECT DATABASE()')->fetchColumn()==='syzondmr_capacity_test','Isolated database required');
pipeline_artifact_schema($d);$root=sys_get_temp_dir().'/catalog-artifact-test-'.bin2hex(random_bytes(8));mkdir($root,0700);
$d->beginTransaction();
try{
 foreach(['google_play'=>'mobile','steam'=>'windows'] as $provider=>$platform){
  $now=time();$appid=random_int(4200000000,4290000000);$package=$provider==='steam'?'steam:'.$appid:'com.artifact.test.g'.$appid;
  $d->prepare('INSERT INTO games(package,platform,title,is_upcoming) VALUES(?,?,?,1)')->execute([$package,$platform,'Before import']);$id=(int)$d->lastInsertId();
  $d->prepare('INSERT INTO pipeline_cycles(state,created_at) VALUES(?,?)')->execute([$provider==='steam'?'steam':'play',$now]);$cycle=(int)$d->lastInsertId();
  $d->prepare('INSERT INTO pipeline_stages(cycle_id,provider,max_game_id,cursor_id) VALUES(?,?,?,?)')->execute([$cycle,$provider,$id,$id-1]);
  $d->prepare('UPDATE pipeline_control SET active_cycle=?,paused=0 WHERE id=1')->execute([$cycle]);
  $directory=$root.'/'.$provider;$export=pipeline_artifact_export($cycle,$provider,$directory);
  artifact_check(count($export['files'])===61,'Snapshot did not include all60 slots plus known identities');
  // Reproduce a crash after files/manifest are durable but before registration.
  // Database changes and a different due-time must never rewrite the snapshot.
  $d->prepare('DELETE FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? AND slot=0')->execute([$cycle,$provider]);
  $d->prepare("UPDATE games SET availability='removed' WHERE id=?")->execute([$id]);
  artifact_check(pipeline_artifact_export($cycle,$provider,$directory)===$export,'Snapshot changed during registration recovery');
  $q=$d->prepare('SELECT COUNT(*) FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=?');$q->execute([$cycle,$provider]);
  artifact_check((int)$q->fetchColumn()===60,'Snapshot registration did not recover all slots');
  $original=file_get_contents($directory.'/slot-0.json');file_put_contents($directory.'/slot-0.json',$original.' ');
  try{pipeline_artifact_export($cycle,$provider,$directory);throw new LogicException('Changed snapshot accepted');}
  catch(RuntimeException $e){artifact_check(str_contains($e->getMessage(),'snapshot file changed'),'Unexpected snapshot rejection');}
  artifact_check(file_get_contents($directory.'/slot-0.json')===$original.' ','Corrupt snapshot was silently rewritten');
  file_put_contents($directory.'/slot-0.json',$original);
  $d->prepare("UPDATE games SET availability='live' WHERE id=?")->execute([$id]);

  $q=$d->prepare('SELECT id,lease_token FROM pipeline_batches WHERE cycle_id=? AND provider=?');$q->execute([$cycle,$provider]);$batch=$q->fetch();$slot=(int)$batch['id']%60;
  $inputHash=$export['files']['slot-'.$slot.'.json'];$assignment=json_decode(file_get_contents($directory.'/slot-'.$slot.'.json'),true,512,JSON_THROW_ON_ERROR);
  artifact_check(count($assignment['claims'])===1&&$assignment['claims'][0]['games'][0]['package']===$package,'Wrong exported identities');
  $manifest=$provider==='steam'?['total'=>6000,'page_size'=>100]:['snapshot'=>'2026-12-08_20261208','pages'=>60];pipeline_discovery_plan($cycle,$provider,$manifest);
  $file=$directory.'/commands.jsonl';file_put_contents($file,'');
  try{pipeline_artifact_import($cycle,$provider,$slot,$inputHash,hash_file('sha256',$file),$file,0);throw new LogicException('Incomplete artifact accepted');}
  catch(RuntimeException $e){artifact_check(str_contains($e->getMessage(),'omitted refresh'),'Wrong incomplete error: '.$e->getMessage());}
  $base=['schema'=>2,'cycle'=>$cycle,'provider'=>$provider];
  $submit=$base+['action'=>'submit','batch'=>(int)$batch['id'],'lease_token'=>$batch['lease_token'],'deferred'=>[]];
  if($provider==='steam'){
   $submit+=['checked_at'=>$now,'records'=>[['appid'=>$appid,'name'=>'After import','type'=>'game','windows'=>true,'coming_soon'=>false,'release_ts'=>$now-86400,'is_free'=>false,'rating'=>null,'rating_count'=>0,'rating_checked_at'=>$now,'rating_source'=>'steam_store_summary']],
             'details'=>[['schema'=>1,'appid'=>$appid,'checked_at'=>$now,'description'=>'Verified current description']]];
  }else{
   $submit['records']=[$package=>['metadata'=>['package_name'=>$package,'title'=>'After import','version_name'=>'2.0'],'categories'=>['GAME_PUZZLE'],'commerce'=>[],
                                  'play'=>['package'=>$package,'checked_at'=>$now,'install_count'=>0,'rating_count'=>0]]];
  }
  $commands=[['seq'=>1,'request'=>$submit],['seq'=>2,'request'=>$base+['action'=>'discovery-page','page'=>$slot,'content_hash'=>hash('sha256',''),'total'=>0,'packages'=>[]]]];
  file_put_contents($file,implode("\n",array_map(fn($x)=>json_encode($x,JSON_THROW_ON_ERROR),$commands))."\n");$hash=hash_file('sha256',$file);
  if($provider==='google_play'){
   // Seed the state left by one committed command, then resume from its exact
   // byte boundary. This tests seek recovery; process-kill atomicity is a
   // separate integration check and must not be inferred from this fixture.
   pipeline_request($submit);
   $offset=strlen(json_encode($commands[0],JSON_THROW_ON_ERROR)."\n");
   $d->prepare("UPDATE pipeline_artifact_slots SET result_hash=?,applied_seq=1,applied_offset=1,state='applying' WHERE cycle_id=? AND provider=? AND slot=?")->execute([$hash,$cycle,$provider,$slot]);
   try{pipeline_artifact_import($cycle,$provider,$slot,$inputHash,$hash,$file,2);throw new LogicException('Invalid offset accepted');}
   catch(RuntimeException $e){artifact_check(str_contains($e->getMessage(),'offset'),'Unexpected offset rejection');}
   $d->prepare('UPDATE pipeline_artifact_slots SET applied_offset=? WHERE cycle_id=? AND provider=? AND slot=?')->execute([$offset,$cycle,$provider,$slot]);
  }
  $result=pipeline_artifact_import($cycle,$provider,$slot,$inputHash,$hash,$file,2);
  artifact_check($result['state']==='done'&&$result['applied_seq']===2,'Import did not finish');
  artifact_check(pipeline_artifact_import($cycle,$provider,$slot,$inputHash,$hash,$file,2)===$result,'Replay changed receipt');
  $q=$d->prepare('SELECT g.title,g.is_upcoming,m.rating_count FROM games g JOIN game_metrics m ON m.game_id=g.id WHERE g.id=?');$q->execute([$id]);$saved=$q->fetch();
  artifact_check($saved['title']==='After import'&&(int)$saved['rating_count']===0,'Mutable title/zero ratings not updated');
  if($provider==='steam')artifact_check((int)$saved['is_upcoming']===0,'Released game remained upcoming');
  $q=$d->prepare('SELECT COUNT(*) FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? AND state=\'done\'');$q->execute([$cycle,$provider]);artifact_check((int)$q->fetchColumn()===1,'Unfinished workers marked done');
 }
 echo json_encode(['ok'=>true,'providers'=>2,'snapshot_slots'=>60,'canonical_updates'=>true,'zero_ratings'=>true,'steam_released'=>true,'exact_replay'=>true,'incomplete_rejected'=>true,'other_workers_pending'=>true]),PHP_EOL;
}finally{
 if($d->inTransaction())$d->rollBack();
 foreach(glob($root.'/*/*') as $path)unlink($path);foreach(glob($root.'/*') as $path)rmdir($path);rmdir($root);
}
