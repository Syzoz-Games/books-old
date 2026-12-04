<?php
declare(strict_types=1);require __DIR__.'/checkpoint-routing.php';
foreach(['discovery-current','discovery-pages-current','discovery-page-current','discovery-known','status'] as $action){
 $request=['schema'=>2,'provider'=>'google_play','action'=>$action];
 if(!checkpoint_is_read_only($request))throw new LogicException('Read incorrectly serialized');
 foreach([['schema'=>1],['provider'=>'steam'],['action'=>$action.'-write']] as $change)
  if(checkpoint_is_read_only(array_replace($request,$change)))throw new LogicException('Unrecognized operation bypasses writer slot');
}
foreach(['bind-run','claim','submit','discovery-plan','discovery-page','discovery-submit','discovery-finish','ranking-publish','owners-submit',null] as $action)
 if(checkpoint_is_read_only(['schema'=>2,'provider'=>'google_play','action'=>$action]))throw new LogicException('Write bypasses writer slot');
echo json_encode(['ok'=>true,'reads_only'=>true,'all_writes_keep_slot'=>true]),PHP_EOL;
