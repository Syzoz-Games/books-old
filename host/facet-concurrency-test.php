<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
$db=catalog_v2_db();
if($db->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new RuntimeException('Use the isolated database only');
$source=file_get_contents(__DIR__.'/mobile-write.php');$begin=strpos($source,'function v2_resolve_facet_ids(');$end=strpos($source,"\nfunction v2_save_play(",$begin);
if($begin===false||$end===false)throw new RuntimeException('Resolver missing');
eval(str_replace(['FROM facets ','INTO facets('],['FROM verify_facet_concurrent ','INTO verify_facet_concurrent('],substr($source,$begin,$end-$begin)));
$labels=[];foreach(['common','parent','raced'] as $prefix)for($i=0;$i<5;$i++)$labels[]=$prefix.$i;
if(($argv[1]??'')==='--worker'){
 $db->exec('SET SESSION innodb_lock_wait_timeout=10');$db->beginTransaction();
 $db->query('SELECT COUNT(*) FROM verify_facet_concurrent')->fetchColumn();
 echo "READY\n";flush();if(trim((string)fgets(STDIN))!=='GO')throw new RuntimeException('Missing barrier');
 $ids=v2_resolve_facet_ids($db,'tag',$labels);$db->commit();echo json_encode($ids),PHP_EOL;exit;
}
$created=false;$children=[];
try {
 $db->exec('CREATE TABLE verify_facet_concurrent LIKE facets');$created=true;
 $q=$db->prepare('INSERT INTO verify_facet_concurrent(kind,label) VALUES(?,?)');for($i=0;$i<5;$i++)$q->execute(['tag','common'.$i]);
 for($i=0;$i<8;$i++){
  $p=proc_open([PHP_BINARY,'-d','display_errors=stderr','-d','log_errors=0',__FILE__,'--worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
  if(!is_resource($p))throw new RuntimeException('Cannot start worker');$children[]=[$p,$pipes];
 }
 foreach($children as [$p,$pipes])if(trim((string)fgets($pipes[1]))!=='READY')throw new RuntimeException('Worker failed before barrier');
 // These rows are committed after all eight transaction snapshots exist.
 for($i=0;$i<5;$i++)$q->execute(['tag','parent'.$i]);
 foreach($children as [$p,$pipes]){fwrite($pipes[0],"GO\n");fflush($pipes[0]);fclose($pipes[0]);}
 $answers=[];
 foreach($children as $i=>[$p,$pipes]){
  $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);unset($children[$i]);
  if($exit!==0)throw new RuntimeException('Worker failed: '.$err);$answers[]=json_decode($out,true,512,JSON_THROW_ON_ERROR);
 }
 $expected=$db->query("SELECT label,id FROM verify_facet_concurrent WHERE kind='tag' ORDER BY label")->fetchAll(PDO::FETCH_KEY_PAIR);$expected=array_map('intval',$expected);ksort($expected,SORT_STRING);
 if(count($expected)!==15)throw new RuntimeException('Missing or duplicate labels');
 foreach($answers as $answer)if($answer!==$expected)throw new RuntimeException('Concurrent identity mismatch');
 echo json_encode(['ok'=>true,'workers'=>8,'snapshot_miss_current_read'=>true,'simultaneous_insert'=>true,'identical_ids'=>true,'labels'=>count($expected)]),PHP_EOL;
} finally {
 foreach($children as [$p,$pipes]){if(is_resource($p))proc_terminate($p);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($p))proc_close($p);}
 if($created)$db->exec('DROP TABLE verify_facet_concurrent');
}
