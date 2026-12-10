<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require_once __DIR__.'/category-read.php';
$key=$argv[1]??'';if(!preg_match('/^[a-f0-9]{64}$/D',$key))exit(1);
$dir=v2_group_snapshot_root();$request=$dir.'/'.$key.'.request';
try{
 $input=json_decode((string)file_get_contents($request),true,32,JSON_THROW_ON_ERROR);$kind=$input['kind']??'';$params=$input['params']??null;
 if(!in_array($kind,['category','niche'],true)||!is_array($params)||v2_group_snapshot_key($kind,$params)!==$key)throw new RuntimeException('Invalid grouping job');
 $params['_group_refresh']=true;$fn='v2_'.$kind.'_results';
 for($attempt=0;$attempt<5;$attempt++){$result=$fn($params);if(empty($result['pending'])){echo json_encode(['state'=>'ready','snapshot'=>$result['snapshot'],'groups'=>$result['total']]).PHP_EOL;break;}sleep(1);}
 if(!empty($result['pending']))throw new RuntimeException('Grouping builder busy');
}catch(Throwable $e){error_log('Group snapshot: '.$e->getMessage());file_put_contents($dir.'/'.$key.'.error',(string)time());$failed=true;}
finally{@unlink($dir.'/'.$key.'.queued');@unlink($request);}

if(!empty($failed))exit(1);
