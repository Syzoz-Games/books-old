<?php
require __DIR__.'/play-availability.php';
function check($x,$m){if(!$x)throw new RuntimeException($m);}
$c=json_decode(file_get_contents(__DIR__.'/play-release-regions.json'),true);$at=time();$p='com.example.test';$markets=[];foreach(array_unique(array_merge(['US','GB','IN','BR','DE','JP','KR','ID','CA','AU'],$c['regions'])) as $code)$markets[$code]=['state'=>'not_found','checked_at'=>$at];
$r=['availability'=>'removed','checked_at'=>$at,'evidence'=>'play_rpc_not_found','country_availability'=>['schema'=>1,'package'=>$p,'version'=>$c['source_version'],'markets'=>$markets]];
check(v2_play_country_evidence($p,$r)!==null,'Complete proof rejected');
foreach(['missing','live','old','identity','bare'] as $case){$bad=$r;if($case==='missing')unset($bad['country_availability']['markets']['GB']);if($case==='live')$bad['country_availability']['markets']['GB']['state']='live';if($case==='old')$bad['country_availability']['markets']['GB']['checked_at']=$at-86401;if($case==='identity')$bad['country_availability']['package']='com.wrong';if($case==='bare')unset($bad['country_availability']);$rejected=false;try{v2_play_country_evidence($p,$bad);}catch(InvalidArgumentException $e){$rejected=true;}check($rejected,$case.' accepted');}
$r=['storefront'=>'GB','play'=>['checked_at'=>$at],'country_availability'=>['schema'=>1,'package'=>$p,'version'=>$c['source_version'],'markets'=>['GB'=>['state'=>'live','checked_at'=>$at]]]];
check(v2_play_country_evidence($p,$r)!==null,'Live fallback rejected');echo "Availability validation passed\n";
$us=['availability'=>'removed','checked_at'=>$at,'evidence'=>'play_rpc_not_found','country_availability'=>['schema'=>1,'package'=>$p,'version'=>$c['source_version'],'scope'=>'US','markets'=>['US'=>['state'=>'not_found','checked_at'=>$at]]]];
check(v2_play_country_evidence($p,$us)!==null,'US-scoped removal rejected');
foreach(['foreign','live','missing'] as $case){$bad=$us;if($case==='foreign')$bad['country_availability']['markets']=['GB'=>['state'=>'not_found','checked_at'=>$at]];if($case==='live')$bad['country_availability']['markets']['US']['state']='live';if($case==='missing')unset($bad['country_availability']['markets']['US']);$rejected=false;try{v2_play_country_evidence($p,$bad);}catch(InvalidArgumentException $e){$rejected=true;}check($rejected,'US proof '.$case.' accepted');}
echo "US-only availability validation passed\n";
