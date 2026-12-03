<?php
declare(strict_types=1);require __DIR__.'/pipeline-submit.php';
function rejected(Closure $f):void{try{$f();throw new LogicException('Invalid submission accepted');}catch(InvalidArgumentException $expected){}}
$p='com.example.one';$q='com.example.two';$valid=[$p=>['play'=>['package'=>$p]],$q=>['availability'=>'removed','evidence'=>'play_rpc_not_found']];
pipeline_validate_play_coverage($valid,[$q,$p]);
rejected(fn()=>pipeline_validate_play_coverage([$p=>$valid[$p]],[$p,$q]));
rejected(fn()=>pipeline_validate_play_coverage($valid,[$p]));
rejected(fn()=>pipeline_validate_play_coverage([$p=>['play'=>['package'=>$q]]],[$p]));
rejected(fn()=>pipeline_validate_play_coverage([$p=>['availability'=>'removed']],[$p]));
rejected(fn()=>pipeline_validate_play_coverage([$p=>['error'=>'timeout']],[$p]));
echo json_encode(['ok'=>true,'exact_coverage'=>true,'identity'=>true,'explicit_removal_only'=>true,'errors_not_success'=>true]),PHP_EOL;
