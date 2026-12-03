<?php
declare(strict_types=1);require_once __DIR__.'/bootstrap.php';
// Connection-local operational fixtures shadow real tables; catalog writes roll back in the included test.
$d=catalog_v2_db();$schema=file_get_contents(__DIR__.'/pipeline-owners-schema.sql');
if(preg_match_all('/CREATE TABLE IF NOT EXISTS .*?ENGINE=InnoDB;/s',$schema,$matches)!==2)throw new RuntimeException('Unexpected owner fixture schema');
foreach($matches[0] as $ddl)$d->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',$ddl));
$d->exec("INSERT INTO pipeline_source_limits(source) VALUES('steamspy_all')");
require __DIR__.'/pipeline-owners-test.php';
