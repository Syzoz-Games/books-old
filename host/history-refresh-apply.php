<?php
declare(strict_types=1);
require_once __DIR__.'/play-catalog-write.php';
if(PHP_SAPI!=='cli')throw new LogicException('CLI only');
$path=$argv[1]??'';$hash=$argv[2]??'';$mode=$argv[3]??'';
if(!in_array($mode,['dry-run','apply'],true)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!hash_equals($hash,hash_file('sha256',$path)))throw new InvalidArgumentException('Verified input and explicit mode required');
$records=json_decode(gzdecode(file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);if(!$records||array_is_list($records))throw new InvalidArgumentException('Records required');
$d=catalog_v2_db();$done=0;$samples=0;
foreach(array_chunk($records,25,true) as $batch){$d->beginTransaction();try{
 $packages=array_keys($batch);$q=$d->prepare("SELECT id FROM games WHERE platform='mobile' AND package IN (".implode(',',array_fill(0,count($packages),'?')).') ORDER BY id FOR UPDATE');$q->execute($packages);if(count($q->fetchAll())!==count($packages))throw new RuntimeException('Only existing identities may be refreshed');
 $result=v2_apply_play_catalog_batch($batch,null,true);if($result['created'])throw new RuntimeException('Unexpected game creation');
 if($mode==='dry-run')$d->rollBack();else $d->commit();$done+=count($batch);$samples+=$result['history']['saved_observations']??0;
}catch(Throwable $e){if($d->inTransaction())$d->rollBack();throw $e;}}
echo json_encode(['mode'=>$mode,'games'=>$done,'observations'=>$samples,'input_sha256'=>$hash]),"\n";
