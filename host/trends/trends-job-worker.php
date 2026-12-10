<?php
declare(strict_types=1);if(PHP_SAPI!=='cli'||count($argv)!==2||!preg_match('/^[a-f0-9]{32}$/D',$argv[1]))exit(1);
require __DIR__.'/trends-jobs.php';$id=$argv[1];$root=__DIR__.'/trends-plans';$path=$root.'/'.$id.'.status.json';$generation=null;
try{
 $saved=v2_trends_job_read($root.'/'.$id.'.json');if(!is_array($saved['plan']??null))throw new RuntimeException('Analysis configuration is missing');$plan=$saved['plan'];
 $compiled=v2_trends_compile($plan,time());$generation=v2_trends_generation($compiled);
 // Interactive analyses use the published ID mappings. Catalog maintenance is a separate completion job.
 v2_trends_mapping_generation();
 v2_trends_job_write($path,['state'=>'running','stage'=>'Building result order and groups','percent'=>null,'at'=>time(),'generation'=>$generation]);
 $started=time();
 $progress=function(string $stage)use($path,$generation,$started){v2_trends_job_write($path,['state'=>'running','stage'=>$stage,'percent'=>null,'started_at'=>$started,'at'=>time(),'generation'=>$generation]);};
 $result=v2_trends_build_flow($plan,false,$progress,!empty($saved['fresh']));if($result['state']!=='ready')throw new RuntimeException('This analysis is already being built. Start again shortly.');
 v2_trends_job_write($path,['state'=>'ready','stage'=>'Ready','percent'=>100,'at'=>time(),'generation'=>$generation,'flow_id'=>$result['flow_id']]);
}catch(Throwable $error){
 error_log((string)$error);
 v2_trends_job_write($path,['state'=>'error','stage'=>'Analysis could not finish. Start again to retry.','percent'=>0,'at'=>time(),'generation'=>$generation]);exit(1);
}
