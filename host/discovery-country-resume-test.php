<?php
declare(strict_types=1);
require __DIR__.'/pipeline-discovery-issues.php';
function dc_reject(array $rows):void {try{pipeline_validate_discovery_deferred($rows);}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Invalid discovery evidence accepted');}
$p='com.example.pending';$at=time();$config=json_decode(file_get_contents(__DIR__.'/play-release-regions.json'),true);
$e=['schema'=>1,'package'=>$p,'version'=>$config['source_version'],'markets'=>['US'=>['state'=>'not_found','checked_at'=>$at]]];
$r=['code'=>'play_country_unconfirmed','checked_at'=>$at,'country_availability'=>$e];
pipeline_validate_discovery_deferred([$p=>$r]);
pipeline_validate_discovery_deferred([$p=>['code'=>'play_category_unavailable','checked_at'=>$at]]);
$bad=$r;$bad['country_availability']['package']='com.example.wrong';dc_reject([$p=>$bad]);
$bad=$r;$bad['country_availability']['markets']['US']['checked_at']=$at-86401;dc_reject([$p=>$bad]);
$bad=$r;$bad['code']='play_category_unavailable';dc_reject([$p=>$bad]);
$bad=$r;$bad['unexpected']=1;dc_reject([$p=>$bad]);
echo "Discovery partial country evidence validation passed\n";
