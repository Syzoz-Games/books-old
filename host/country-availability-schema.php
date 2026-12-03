<?php
/** Add optional country evidence to every existing/new row without manufacturing country observations. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/bootstrap.php';
$d=catalog_v2_db();
$d->exec('SET SESSION lock_wait_timeout=5');
$q=$d->query("SHOW COLUMNS FROM games LIKE 'country_availability'");
if(!$q->fetch())$d->exec("ALTER TABLE games ADD COLUMN country_availability TEXT NULL DEFAULT NULL COMMENT 'NULL=unknown; GitHub country observations; never infer worldwide removal from one market', ALGORITHM=INPLACE, LOCK=SHARED");
echo json_encode(['ok'=>true,'column'=>'games.country_availability','default'=>null,'initial_value'=>'unknown']),PHP_EOL;
