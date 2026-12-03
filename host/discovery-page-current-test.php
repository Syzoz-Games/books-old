<?php
declare(strict_types=1);require __DIR__.'/pipeline-protocol.php';$d=catalog_v2_db();
$d->exec('CREATE TEMPORARY TABLE pipeline_control(id INT,active_cycle BIGINT,paused INT)');
$d->exec('CREATE TEMPORARY TABLE pipeline_cycles(id BIGINT,state VARCHAR(16),created_at BIGINT)');
$d->exec('CREATE TEMPORARY TABLE pipeline_discovery_pages(cycle_id BIGINT,provider VARCHAR(16),page_number INT,content_hash CHAR(64),total_items INT,processed INT,packages LONGTEXT NULL)');
$d->exec("INSERT INTO pipeline_cycles(id,state,created_at) VALUES(1,'play',1)");$d->exec('INSERT INTO pipeline_control VALUES(1,1,0)');
$d->exec("INSERT INTO pipeline_discovery_pages(cycle_id,provider,page_number,content_hash,total_items,processed) VALUES(1,'google_play',0,REPEAT('a',64),39,39),(1,'google_play',1,REPEAT('b',64),50,25)");
function page(int $n):array{return pipeline_request(['schema'=>2,'action'=>'discovery-page-current','cycle'=>1,'provider'=>'google_play','page'=>$n]);}
if(page(0)!==['page'=>['processed'=>39,'total'=>39]]||page(1)!==['page'=>['processed'=>25,'total'=>50]]||page(2)!==['page'=>null])throw new LogicException('Page lookup mismatch');
echo json_encode(['ok'=>true,'completed_page_resume'=>true,'partial_page_resume'=>true,'unknown_page'=>true,'temporary_tables_only'=>true]),PHP_EOL;
