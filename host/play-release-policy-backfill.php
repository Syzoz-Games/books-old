<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/bootstrap.php';require __DIR__.'/transactions.php';require __DIR__.'/generation.php';require __DIR__.'/play-release-policy.php';
// One bounded, resumable chunk per invocation; never runs during a page request.
$after=filter_var($argv[1]??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);$limit=filter_var($argv[2]??'100',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>500]]);
if($after===false||$limit===false)throw new InvalidArgumentException('Usage: php play-release-policy-backfill.php AFTER_ID [1..500]');
$db=catalog_v2_db();$q=$db->prepare("SELECT id FROM games WHERE platform='mobile' AND availability='live' AND id>? ORDER BY id LIMIT ".$limit);$q->execute([$after]);$ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));$changed=v2_atomic($db,static function()use($db,$ids):int{$changed=0;foreach($ids as $id)$changed+=(int)v2_resolve_play_release($db,$id);if($changed)v2_advance_catalog_generation(false,false);return $changed;});
echo json_encode(['after_id'=>$after,'next_id'=>$ids?end($ids):$after,'scanned'=>count($ids),'changed'=>$changed,'done'=>count($ids)<$limit]),PHP_EOL;
