<?php
declare(strict_types=1);require __DIR__.'/pipeline-cleanup.php';$d=catalog_v2_db();
// Connection-local tables shadow operational names; actual saved rows are never touched.
$d->exec('CREATE TEMPORARY TABLE pipeline_cycles(id BIGINT PRIMARY KEY,state VARCHAR(16))');$d->exec('CREATE TEMPORARY TABLE pipeline_control(id INT,active_cycle BIGINT)');$d->exec('INSERT INTO pipeline_control VALUES(1,6)');
foreach(['pipeline_artifact_slots','pipeline_artifact_observations','pipeline_discovery_retry_receipts','pipeline_index_items','pipeline_discovery_pages','pipeline_batches','pipeline_ranking_receipts','pipeline_discovery_plans','pipeline_runs','pipeline_index_runs','pipeline_stages'] as $table)$d->exec('CREATE TEMPORARY TABLE '.$table.'(cycle_id BIGINT,KEY(cycle_id))');
$d->exec('CREATE TEMPORARY TABLE pipeline_owner_runs(cycle_id BIGINT,source_cycle BIGINT NULL,completed_at BIGINT,KEY(cycle_id))');$d->exec("INSERT INTO pipeline_cycles VALUES(0,'done'),(1,'done'),(2,'done'),(3,'done'),(4,'done'),(5,'done'),(6,'steam')");$d->prepare('INSERT INTO pipeline_owner_runs VALUES(2,NULL,?)')->execute([time()]);
$d->prepare('INSERT INTO pipeline_owner_runs VALUES(0,NULL,?),(6,0,?)')->execute([time()-172800,time()]);
foreach([0,1,2,3,4,5,6] as $id)$d->prepare('INSERT INTO pipeline_batches VALUES(?)')->execute([$id]);
foreach([1,3,6] as $id)$d->prepare('INSERT INTO pipeline_artifact_slots VALUES(?)')->execute([$id]);
foreach([1,3,6] as $id)$d->prepare('INSERT INTO pipeline_artifact_observations VALUES(?)')->execute([$id]);
$delivery=sys_get_temp_dir().'/catalog-cleanup-test-'.bin2hex(random_bytes(8));mkdir($delivery,0700);mkdir($delivery.'/1-google_play',0700);
try{
 file_put_contents($delivery.'/not-a-directory','fixture');
 try{pipeline_prune_completed(3,1,$delivery.'/not-a-directory');throw new LogicException('Cleanup accepted unreadable delivery state');}
 catch(RuntimeException $error){if($error->getMessage()!=='Cannot inspect pending artifact cleanup')throw $error;}
 finally{unlink($delivery.'/not-a-directory');}
 pipeline_prune_completed(3,1,$delivery);
 if((int)$d->query('SELECT COUNT(*) FROM pipeline_cycles WHERE id=1')->fetchColumn()!==1||(int)$d->query('SELECT COUNT(*) FROM pipeline_artifact_slots WHERE cycle_id=1')->fetchColumn()!==1)throw new LogicException('Cleanup discarded pending artifact ownership');
 if((int)$d->query('SELECT COUNT(*) FROM pipeline_artifact_slots WHERE cycle_id=3')->fetchColumn()!==0)throw new LogicException('Cleanup retained retired artifact slots');
 rmdir($delivery.'/1-google_play');
 $result=pipeline_prune_completed(3,1,$delivery);
}finally{if(is_dir($delivery.'/1-google_play'))rmdir($delivery.'/1-google_play');rmdir($delivery);}
$ids=array_map('intval',$d->query('SELECT id FROM pipeline_cycles ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));if($ids!==[0,2,4,5,6])throw new LogicException('Cleanup removed protected cycle or retained expired cycle');
$batchIds=array_map('intval',$d->query('SELECT cycle_id FROM pipeline_batches ORDER BY cycle_id')->fetchAll(PDO::FETCH_COLUMN));if($batchIds!==[0,2,4,5,6])throw new LogicException('Cleanup touched protected receipts');
$artifactIds=array_map('intval',$d->query('SELECT cycle_id FROM pipeline_artifact_slots ORDER BY cycle_id')->fetchAll(PDO::FETCH_COLUMN));if($artifactIds!==[6])throw new LogicException('Cleanup leaked artifact slots or removed active assignments');
$observationIds=array_map('intval',$d->query('SELECT cycle_id FROM pipeline_artifact_observations ORDER BY cycle_id')->fetchAll(PDO::FETCH_COLUMN));if($observationIds!==[6])throw new LogicException('Cleanup leaked artifact observations or removed active observations');
echo json_encode(['ok'=>true,'recent_cycles_preserved'=>true,'owner_cache_preserved'=>true,'active_cycle_preserved'=>true,'old_receipts_removed'=>true,'isolated'=>true,'result'=>$result]),PHP_EOL;
