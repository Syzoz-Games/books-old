<?php
declare(strict_types=1);
/** Real MariaDB parity/performance check, restricted to the isolated database. */
require __DIR__.'/bootstrap.php';
$db=catalog_v2_db();
if($db->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new RuntimeException('Use the isolated capacity database only');
$source=file_get_contents(__DIR__.'/mobile-write.php');
$begin=strpos($source,'function v2_resolve_facet_ids(');$end=strpos($source,"\nfunction v2_save_play(",$begin);
if($begin===false||$end===false)throw new RuntimeException('Facet resolver missing');
$body=substr($source,$begin,$end-$begin);
$body=str_replace(['FROM facets ','INTO facets('],['FROM verify_facet_lookup ','INTO verify_facet_lookup('],$body);
eval($body);
function facet_reference(PDO $db,string $kind,array $labels):array {
 if(!$db->inTransaction())throw new LogicException('Facet resolution requires a transaction');
 $labels=array_values(array_unique($labels));sort($labels,SORT_STRING);$ids=[];
 $find=$db->prepare('SELECT id FROM verify_facet_lookup WHERE kind=? AND label=?');
 $insert=$db->prepare('INSERT IGNORE INTO verify_facet_lookup(kind,label) VALUES(?,?)');
 $current=$db->prepare('SELECT id FROM verify_facet_lookup WHERE kind=? AND label=? LOCK IN SHARE MODE');
 foreach($labels as $label){$find->execute([$kind,$label]);$id=$find->fetchColumn();if($id===false){$insert->execute([$kind,$label]);$current->execute([$kind,$label]);$id=$current->fetchColumn();if($id===false)throw new RuntimeException('Facet identity unavailable');}$ids[$label]=(int)$id;}
 return $ids;
}
function facet_check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$created=false;
try {
 $db->exec('CREATE TEMPORARY TABLE verify_facet_lookup LIKE facets');$created=true;
 $rejected=false;try{v2_resolve_facet_ids($db,'tag',[]);}catch(LogicException $e){$rejected=true;}
 facet_check($rejected,'Missing transaction was accepted');
 $db->beginTransaction();
 $labels=['Action','action','ACTION','Café','Cafe','café','日本語','🎮','0','001','space label','quote\'label'];
 for($i=0;$i<425;$i++)$labels[]='fixture-tag-'.$i;
 $expected=facet_reference($db,'tag',$labels);
 facet_check(v2_resolve_facet_ids($db,'tag',array_reverse([...$labels,'Action']))===$expected,'Existing/collated/chunked mapping changed');
 $new=['new-tag','NEW-TAG','new-é','new-e'];
 $actual=v2_resolve_facet_ids($db,'tag',$new);
 facet_check($actual===facet_reference($db,'tag',$new),'Missing/collated mapping changed');
 $engines=v2_resolve_facet_ids($db,'engine',['Action']);
 facet_check($engines['Action']!==$expected['Action'],'Facet kinds collided');
 facet_check(v2_resolve_facet_ids($db,'tag',[])===[],'Empty labels changed');
 $db->commit();
 $db->beginTransaction();$aborted=v2_resolve_facet_ids($db,'tag',['rollback-label']);$db->rollBack();
 $db->beginTransaction();$fresh=v2_resolve_facet_ids($db,'tag',['rollback-label']);
 facet_check($fresh===facet_reference($db,'tag',['rollback-label']),'Rolled-back identity was reused');$db->commit();
 $sample=array_slice($labels,0,25);$times=[];$db->beginTransaction();
 foreach(['reference'=>'facet_reference','batched'=>'v2_resolve_facet_ids'] as $name=>$fn){
  $start=microtime(true);for($i=0;$i<100;$i++)$fn($db,'tag',$sample);
  $times[$name]=round((microtime(true)-$start)*1000,2);
 }
 $db->rollBack();
 echo json_encode(['ok'=>true,'source_sha256'=>hash('sha256',$source),'labels'=>count($labels),'case_accent_unicode_numeric_parity'=>true,'missing_labels'=>true,'chunk_boundary'=>true,'transaction_rollback'=>true,'kinds_isolated'=>true,'lookup_queries_per_25_labels'=>['reference'=>25,'batched'=>1],'milliseconds_for_100_calls'=>$times]),PHP_EOL;
} finally {
 if($db->inTransaction())$db->rollBack();
 if($created)$db->exec('DROP TEMPORARY TABLE verify_facet_lookup');
}
