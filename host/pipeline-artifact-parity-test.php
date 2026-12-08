<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/pipeline-artifacts.php';
require_once __DIR__.'/play-catalog-write.php';
function parity_check(bool $ok,string $why):void {if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();
parity_check($d->query('SELECT DATABASE()')->fetchColumn()==='syzondmr_capacity_test','Isolated capacity database required');
// Schema DDL must happen before the rollback-only fixture transaction.
pipeline_artifact_schema($d);
$root=sys_get_temp_dir().'/catalog-artifact-parity-'.bin2hex(random_bytes(8));
parity_check(mkdir($root,0700),'Cannot create private fixture directory');
$d->beginTransaction();
try {
 $now=time();$observed=$now-600;$before=$observed-86400;$release=$before-86400;
 $package='com.artifact.parity.g'.bin2hex(random_bytes(8));
 $seed=['metadata'=>['package_name'=>$package,'title'=>'Before parity','version_name'=>'1.0'],
        'categories'=>['GAME_ACTION'],'commerce'=>['is_free'=>true,'ads_supported'=>true,'iap'=>true,'price'=>'0'],
        'play'=>['package'=>$package,'checked_at'=>$before,'install_count'=>19,'rating'=>4.5,'rating_count'=>9]];
 v2_apply_play_catalog_batch([$package=>$seed],null,true);
 $q=$d->prepare('SELECT id FROM games WHERE package=?');$q->execute([$package]);$id=(int)$q->fetchColumn();
 parity_check($id>0,'Seed game missing');
 $d->prepare('UPDATE games SET release_ts=? WHERE id=?')->execute([$release,$id]);
 v2_apply_market_rows($d,$id,[['code'=>'BR','rating'=>4.5,'status'=>'ok','checked_at'=>$before],
                           ['code'=>'DE','rating'=>4.2,'status'=>'ok','checked_at'=>$before]],false);
 $d->prepare("INSERT INTO pipeline_cycles(state,created_at) VALUES('play',?)")->execute([$now]);$cycle=(int)$d->lastInsertId();
 $d->prepare("INSERT INTO pipeline_stages(cycle_id,provider,max_game_id,cursor_id) VALUES(?,'google_play',?,?)")->execute([$cycle,$id,$id-1]);
 $d->prepare('UPDATE pipeline_control SET active_cycle=?,paused=0 WHERE id=1')->execute([$cycle]);
 $export=pipeline_artifact_export($cycle,'google_play',$root);
 $q=$d->prepare("SELECT id,lease_token FROM pipeline_batches WHERE cycle_id=? AND provider='google_play'");$q->execute([$cycle]);$batches=$q->fetchAll();
 parity_check(count($batches)===1,'Expected exactly one fixture assignment');$batch=$batches[0];$slot=(int)$batch['id']%60;
 pipeline_discovery_plan($cycle,'google_play',['snapshot'=>'2026-12-08_20261208','pages'=>60]);
 $base=['schema'=>2,'cycle'=>$cycle,'provider'=>'google_play'];
 $record=['metadata'=>['package_name'=>$package,'title'=>'After parity','version_name'=>'2.0'],
          'categories'=>['GAME_PUZZLE'],'commerce'=>['is_free'=>false,'ads_supported'=>false,'iap'=>false,'price'=>'$1.99'],
          'play'=>['package'=>$package,'checked_at'=>$observed,'install_count'=>0,'rating'=>null,'rating_count'=>0,
                   // Even an old collector supplying a date must not replace a saved game's original release.
                   'release_ts'=>$observed,'release_source'=>'google_play','install_display'=>null],
          'market_ratings'=>[['code'=>'BR','rating'=>null,'status'=>'not_rated','checked_at'=>$observed],
                            ['code'=>'DE','rating'=>null,'status'=>'unavailable','checked_at'=>$observed]]];
 $submit=$base+['action'=>'submit','batch'=>(int)$batch['id'],'lease_token'=>$batch['lease_token'],'records'=>[$package=>$record],'deferred'=>[]];
 $page=$base+['action'=>'discovery-page','page'=>$slot,'content_hash'=>hash('sha256',''),'total'=>0,'packages'=>[]];
 $read=function()use($d,$id):array {
  $queries=[
   'game'=>'SELECT title,release_ts,availability,catalog_checked_at FROM games WHERE id=?',
   'commerce'=>'SELECT is_free,ads_supported,iap,price FROM game_commerce WHERE game_id=?',
   'metrics'=>'SELECT installs,rating,rating_count,installs_checked_at,rating_checked_at FROM game_metrics WHERE game_id=?',
   'countries'=>'SELECT market_code,rating,status,checked_at FROM game_market_ratings WHERE game_id=? ORDER BY market_code',
   'samples'=>'SELECT observed_at,total_installs,period FROM install_samples WHERE game_id=? ORDER BY observed_at',
   'history'=>'SELECT revision,HEX(payload_hash) AS payload_hash,first_observed_at FROM install_history_state WHERE game_id=?',
   'categories'=>'SELECT category FROM game_categories WHERE game_id=? ORDER BY category',
   'details'=>'SELECT install_display FROM play_details WHERE game_id=?'];
  $out=[];foreach($queries as $name=>$sql){$q=$d->prepare($sql);$q->execute([$id]);$out[$name]=$q->fetchAll(PDO::FETCH_ASSOC);}return $out;
 };
 // Validate the synthetic record through the same canonical writer before
 // pipeline record-isolation can convert its exception to a deferred receipt.
 // Roll back the preflight so both compared paths still start identically.
 $d->exec('SAVEPOINT parity_preflight');
 try {
  $preflight=v2_apply_update_envelope(['schema'=>1,'kind'=>'google_play','details_mode'=>'worker_patch','records'=>[$package=>$record]]);
  parity_check(($preflight['regional_ratings_deferred']??0)===1,'Expected only DE country observation deferred');
 } catch(Throwable $error) {
  throw new LogicException('Parity canonical preflight: '.get_class($error).': '.$error->getMessage().' at '.basename($error->getFile()).':'.$error->getLine(),0,$error);
 } finally {$d->exec('ROLLBACK TO SAVEPOINT parity_preflight');$d->exec('RELEASE SAVEPOINT parity_preflight');}
 $d->exec('SAVEPOINT parity_baseline');
 $directReceipt=pipeline_request($submit);pipeline_request($page);$direct=$read();
 parity_check(($directReceipt['result']['deferred_observations']??0)===0,'Direct fixture was deferred: '.json_encode($directReceipt,JSON_THROW_ON_ERROR));
 parity_check($direct['game'][0]['title']==='After parity','Direct title did not update');
 parity_check((int)$direct['game'][0]['release_ts']===$release,'Saved original release changed');
 foreach(['is_free','ads_supported','iap'] as $key)parity_check((int)$direct['commerce'][0][$key]===0,'False commerce flag lost: '.$key);
 parity_check((int)$direct['metrics'][0]['installs']===0&&(int)$direct['metrics'][0]['rating_count']===0&&$direct['metrics'][0]['rating']===null,'Zero/null metrics not applied');
 parity_check((int)$direct['metrics'][0]['installs_checked_at']===$observed,'Install timestamp replaced with receipt time');
 $markets=array_column($direct['countries'],null,'market_code');
 parity_check($markets['BR']['rating']===null&&$markets['BR']['status']==='not_rated'&&(int)$markets['BR']['checked_at']===$observed,'Verified unrated country not updated');
 parity_check((float)$markets['DE']['rating']===4.2&&$markets['DE']['status']==='ok'&&(int)$markets['DE']['checked_at']===$before,'Unavailable country erased saved values');
 $samples=array_values(array_filter($direct['samples'],fn($r)=>(int)$r['observed_at']===$observed));
 parity_check(count($samples)===1&&(int)$samples[0]['total_installs']===0,'Original observed-at zero history point missing');
 $d->exec('ROLLBACK TO SAVEPOINT parity_baseline');
 $file=$root.'/commands.jsonl';$commands=[['seq'=>1,'request'=>$submit],['seq'=>2,'request'=>$page]];
 parity_check(file_put_contents($file,implode("\n",array_map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR),$commands))."\n")!==false,'Cannot write fixture journal');
 $hash=hash_file('sha256',$file);$inputHash=$export['files']['slot-'.$slot.'.json'];
 $result=pipeline_artifact_import($cycle,'google_play',$slot,$inputHash,$hash,$file,2);
 parity_check($result['state']==='done','Artifact fixture did not finish');$artifact=$read();
 foreach($direct as $name=>$expected)parity_check($artifact[$name]===$expected,'Artifact/direct mismatch: '.$name);
 parity_check(pipeline_artifact_import($cycle,'google_play',$slot,$inputHash,$hash,$file,2)===$result,'Replay receipt changed');
 parity_check($read()===$artifact,'Replay changed catalog or history values');
 echo json_encode(['ok'=>true,'direct_artifact_parity'=>true,'tables_compared'=>array_keys($direct),'zero_false_values'=>true,
                   'country_unavailable_preserved'=>true,'original_history_timestamp'=>true,'existing_release_preserved'=>true,'exact_replay'=>true,'rollback_only'=>true]),PHP_EOL;
} finally {
 if($d->inTransaction())$d->rollBack();
 foreach(glob($root.'/*') as $path)if(is_file($path))unlink($path);
 rmdir($root);
}
