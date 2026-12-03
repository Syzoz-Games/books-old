<?php
declare(strict_types=1);
require __DIR__.'/play-release-policy-test.php';
function catalog_v2_db():PDO{global $db;return $db;}
function v2_atomic(PDO $db,callable $fn):mixed{$db->beginTransaction();try{$r=$fn();$db->commit();return $r;}catch(Throwable $e){$db->rollBack();throw $e;}}
$generations=0;
function v2_advance_catalog_generation(bool $niche,bool $trends):string{global $generations;release_check(!$niche&&!$trends,'Date backfill must not trigger grouping rebuild');$generations++;return (string)$generations;}
$db->exec("INSERT INTO games VALUES(2,'mobile','removed',NULL,1500000000,'update');INSERT INTO game_details VALUES(2,'2026-12-03','google_play')");
$source=file_get_contents(__DIR__.'/play-release-policy-backfill.php');$source=substr($source,strpos($source,'$after='));$argv=['fixture','0','100'];
ob_start();eval($source);$first=json_decode(ob_get_clean(),true,512,JSON_THROW_ON_ERROR);release_check($first['changed']===1&&$first['scanned']===1&&$generations===1,'Changed backfill did not invalidate once');
ob_start();eval($source);$second=json_decode(ob_get_clean(),true,512,JSON_THROW_ON_ERROR);release_check($second['changed']===0&&$generations===1,'Idempotent backfill invalidated caches');
echo json_encode(['ok'=>true,'actual_backfill'=>true,'generation_once_per_changed_chunk'=>true,'no_grouping_invalidation'=>true,'idempotent_resume'=>true]),PHP_EOL;
