<?php
declare(strict_types=1);require __DIR__.'/pipeline-cleanup.php';$d=catalog_v2_db();
// Connection-local tables shadow operational names; actual saved rows are never touched.
$d->exec('CREATE TEMPORARY TABLE pipeline_cycles(id BIGINT PRIMARY KEY,state VARCHAR(16))');$d->exec('CREATE TEMPORARY TABLE pipeline_control(id INT,active_cycle BIGINT)');$d->exec('INSERT INTO pipeline_control VALUES(1,6)');
foreach(['pipeline_index_items','pipeline_discovery_pages','pipeline_batches','pipeline_ranking_receipts','pipeline_discovery_plans','pipeline_runs','pipeline_index_runs','pipeline_stages'] as $table)$d->exec('CREATE TEMPORARY TABLE '.$table.'(cycle_id BIGINT,KEY(cycle_id))');
$d->exec('CREATE TEMPORARY TABLE pipeline_owner_runs(cycle_id BIGINT,source_cycle BIGINT NULL,completed_at BIGINT,KEY(cycle_id))');$d->exec("INSERT INTO pipeline_cycles VALUES(0,'done'),(1,'done'),(2,'done'),(3,'done'),(4,'done'),(5,'done'),(6,'steam')");$d->prepare('INSERT INTO pipeline_owner_runs VALUES(2,NULL,?)')->execute([time()]);
$d->prepare('INSERT INTO pipeline_owner_runs VALUES(0,NULL,?),(6,0,?)')->execute([time()-172800,time()]);
foreach([0,1,2,3,4,5,6] as $id)$d->prepare('INSERT INTO pipeline_batches VALUES(?)')->execute([$id]);
$result=pipeline_prune_completed(3,1);$ids=array_map('intval',$d->query('SELECT id FROM pipeline_cycles ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));if($ids!==[0,2,4,5,6])throw new LogicException('Cleanup removed protected cycle or retained expired cycle');
$batchIds=array_map('intval',$d->query('SELECT cycle_id FROM pipeline_batches ORDER BY cycle_id')->fetchAll(PDO::FETCH_COLUMN));if($batchIds!==[0,2,4,5,6])throw new LogicException('Cleanup touched protected receipts');
echo json_encode(['ok'=>true,'recent_cycles_preserved'=>true,'owner_cache_preserved'=>true,'active_cycle_preserved'=>true,'old_receipts_removed'=>true,'isolated'=>true,'result'=>$result]),PHP_EOL;
