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
$binding=['schema'=>2,'provider'=>'google_play','action'=>'bind-run'];
if(!checkpoint_is_run_binding($binding))throw new LogicException('Binding still waits on catalog writer');
foreach([['schema'=>1],['provider'=>'steam'],['action'=>'claim'],['action'=>'discovery-submit'],['action'=>'checkpoint-batch']] as $change)
 if(checkpoint_is_run_binding(array_replace($binding,$change)))throw new LogicException('Catalog mutation misclassified as binding');
echo json_encode(['ok'=>true,'reads_only'=>true,'catalog_writes_keep_slot'=>true,'binding_has_independent_row_lock'=>true]),PHP_EOL;
