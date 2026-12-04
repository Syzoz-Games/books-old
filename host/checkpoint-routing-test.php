<?php
declare(strict_types=1);require __DIR__.'/checkpoint-routing.php';
foreach(['google_play','steam'] as $provider){
foreach(['discovery-current','discovery-pages-current','discovery-page-current','discovery-known','discovery-retry-current','release-current','status'] as $action){
 $request=['schema'=>2,'provider'=>$provider,'action'=>$action];
 if(!checkpoint_is_read_only($request))throw new LogicException('Read incorrectly serialized');
 foreach([['schema'=>1],['provider'=>'unknown'],['action'=>$action.'-write']] as $change)
  if(checkpoint_is_read_only(array_replace($request,$change)))throw new LogicException('Unrecognized operation bypasses writer slot');
}
foreach(['bind-run','claim','submit','release-submit','discovery-plan','discovery-page','discovery-submit','discovery-finish','discovery-retry-submit','ranking-publish','owners-state','owners-reserve','owners-submit',null] as $action)
 if(checkpoint_is_read_only(['schema'=>2,'provider'=>$provider,'action'=>$action]))throw new LogicException('Write bypasses writer slot');
$binding=['schema'=>2,'provider'=>$provider,'action'=>'bind-run'];
if(!checkpoint_is_run_binding($binding))throw new LogicException('Binding still waits on catalog writer');
foreach([['schema'=>1],['provider'=>'unknown'],['action'=>'claim'],['action'=>'discovery-submit'],['action'=>'checkpoint-batch']] as $change)
 if(checkpoint_is_run_binding(array_replace($binding,$change)))throw new LogicException('Catalog mutation misclassified as binding');
}
echo json_encode(['ok'=>true,'providers'=>['google_play','steam'],'reads_only'=>true,'catalog_writes_keep_slot'=>true,'binding_has_independent_row_lock'=>true]),PHP_EOL;
