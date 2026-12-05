<?php
declare(strict_types=1);
// Execute each case in a NEW PHP process: seeding via the catalog writer loads
// dependencies that a standalone release HTTP request has never included.
require __DIR__.'/pipeline-protocol.php';
$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
if(function_exists('v2_update_play_metrics')||function_exists('v2_resolve_play_release'))throw new LogicException('Test requires a cold protocol entry point');
$case=$argv[1]??'';
if(!in_array($case,['found','spy','progress','exhausted','unavailable'],true))throw new InvalidArgumentException('Expected release case');
foreach(['pipeline_control','pipeline_cycles','play_release_search','play_release_search_receipts'] as $table){
 $ddl=$d->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];
 $d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
}
$d->beginTransaction();
try{
 $at=time();$package='com.release.cold'.bin2hex(random_bytes(6));$slot=crc32($package)%60;
 $regions=json_decode(file_get_contents(__DIR__.'/play-release-regions.json'),true,32,JSON_THROW_ON_ERROR);$count=count($regions['regions']);
 $start=$case==='exhausted'?$count-1:0;
 $d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(1,'play',1)");$d->exec('INSERT INTO pipeline_control VALUES(1,1,0)');
 $d->prepare("INSERT INTO games(package,platform,title,availability,release_basis) VALUES(?,'mobile','Cold release fixture','live','unknown')")->execute([$package]);$id=(int)$d->lastInsertId();
 $d->prepare('INSERT INTO game_metrics(game_id,installs,rating) VALUES(?,123,4.2)')->execute([$id]);
 $d->prepare('INSERT INTO install_history_state(game_id,revision,payload_hash,uploaded_at,first_observed_at) VALUES(?,1,UNHEX(?),?,?)')->execute([$id,str_repeat('a',64),$at,$at-100]);
 $d->prepare('INSERT INTO play_release_search(game_id,worker_slot,region_version,listing_revision,next_region) VALUES(?,?,?,?,?)')->execute([$id,$slot,$regions['source_version'],'v1',$start]);
 $result=['listing_revision'=>'v1','next_region'=>match($case){'found'=>3,'progress'=>8,'exhausted'=>$count,'unavailable','spy'=>0}];
 if($case==='found')$result['release_ts']=1541107768;
 if($case==='spy')$result+=['release_ts'=>1541107768,'release_source'=>'appstorespy'];
 if($case==='unavailable')$result['unavailable']=true;
 $request=['schema'=>2,'action'=>'release-submit','cycle'=>1,'provider'=>'google_play','slot'=>$slot,'region_version'=>$regions['source_version'],'start_region'=>$start,'checked_at'=>$at,'results'=>[$package=>$result]];
 $receipt=pipeline_request($request);
 if($receipt['state']!=='committed'||pipeline_request($request)!==$receipt)throw new LogicException('Missing or unstable standalone receipt');
 $q=$d->prepare('SELECT release_basis,release_ts,store_release_ts,rs.source store_release_source FROM games g LEFT JOIN play_release_sources rs ON rs.game_id=g.id WHERE g.id=?');$q->execute([$id]);$game=$q->fetch(PDO::FETCH_ASSOC);
 $expectedBasis=match($case){'found','spy'=>'store','exhausted'=>'recorded',default=>'unknown'};
 $expectedDate=match($case){'found','spy'=>1541107768,'exhausted'=>$at-100,default=>null};
 if($case==='spy'&&$game['store_release_source']!=='appstorespy')throw new LogicException('Preferred release provenance lost');
 if($game['release_basis']!==$expectedBasis||($game['release_ts']===null?null:(int)$game['release_ts'])!==$expectedDate)throw new LogicException('Wrong resolved release');
 $q=$d->prepare('SELECT installs,rating FROM game_metrics WHERE game_id=?');$q->execute([$id]);$metrics=$q->fetch();
 if((int)$metrics['installs']!==123||(float)$metrics['rating']!==4.2)throw new LogicException('Release request changed unrelated metrics');
 echo json_encode(['ok'=>true,'case'=>$case,'cold_request'=>true,'idempotent'=>true,'unrelated_metrics_preserved'=>true,'all_changes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
