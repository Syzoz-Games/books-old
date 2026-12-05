<?php
declare(strict_types=1);
// One-time migration: preserve dates and old region evidence, add only missing
// preferred-source checks. Small ID ranges avoid a long catalog transaction.
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/bootstrap.php';
$d=catalog_v2_db();$cycle=(int)$d->query('SELECT COALESCE(active_cycle,0) FROM pipeline_control WHERE id=1')->fetchColumn();
$max=(int)$d->query('SELECT MAX(id) FROM games')->fetchColumn();$added=0;
$q=$d->prepare("INSERT IGNORE INTO play_appstorespy_checks(game_id,worker_slot,state,reason,checked_at,retry_after_cycle) SELECT g.id,MOD(CRC32(g.package),60),'retry','unverified',0,? FROM games g LEFT JOIN play_release_sources s ON s.game_id=g.id LEFT JOIN play_appstorespy_checks c ON c.game_id=g.id WHERE g.id>? AND g.id<=? AND g.platform='mobile' AND g.availability='live' AND s.game_id IS NULL AND c.game_id IS NULL");
for($start=0;$start<$max;$start+=5000){$q->execute([$cycle,$start,min($max,$start+5000)]);$added+=$q->rowCount();usleep(50000);}
echo json_encode(['queued'=>$added,'due_after_cycle'=>$cycle,'existing_dates_preserved'=>true,'existing_evidence_preserved'=>true]),PHP_EOL;
