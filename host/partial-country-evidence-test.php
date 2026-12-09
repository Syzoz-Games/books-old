<?php
declare(strict_types=1);
require __DIR__.'/pipeline-issues.php';
function partial_check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$c=json_decode(file_get_contents(__DIR__.'/play-release-regions.json'),true);$p='com.example.partial';$at=time();
$e=['schema'=>1,'package'=>$p,'version'=>$c['source_version'],'markets'=>['US'=>['state'=>'not_found','checked_at'=>$at-10],'GB'=>['state'=>'live','checked_at'=>$at]]];
partial_check(v2_play_partial_country_evidence($p,$e,$at)===$e,'Valid mixed evidence rejected');
pipeline_validate_outcomes('google_play',[$p],[],[$p=>['code'=>'play_country_unconfirmed','checked_at'=>$at,'country_availability'=>$e]]);
foreach(['identity','version','state','future','old','empty','unknown','extra'] as $case){$bad=$e;switch($case){case 'identity':$bad['package']='com.other';break;case 'version':$bad['version']='old';break;case 'state':$bad['markets']['GB']['state']='timeout';break;case 'future':$bad['markets']['GB']['checked_at']=$at+1;break;case 'old':$bad['markets']['US']['checked_at']=$at-86401;break;case 'empty':$bad['markets']=[];break;case 'unknown':$bad['markets']['ZZ']=$bad['markets']['GB'];break;case 'extra':$bad['markets']['GB']['unexpected']='field';}
 $failed=false;try{v2_play_partial_country_evidence($p,$bad,$at);}catch(InvalidArgumentException $x){$failed=true;}partial_check($failed,'Accepted '.$case);
}
partial_check(pipeline_country_evidence_newer(null,$e),'Initial evidence not accepted');
partial_check(!pipeline_country_evidence_newer(json_encode($e),$e),'Replay overwrites evidence');
$old=$e;$old['markets']['GB']['checked_at']=$at-1;partial_check(!pipeline_country_evidence_newer(json_encode($e),$old),'Older evidence overwrites');
$new=$e;$new['markets']['GB']['checked_at']=$at+1;partial_check(pipeline_country_evidence_newer(json_encode($e),$new),'New evidence rejected');
foreach(['steam_listing_unavailable','provider_read_failed'] as $code){$bad=['code'=>$code,'checked_at'=>$at,'country_availability'=>$e];$failed=false;try{pipeline_validate_outcomes('google_play',[$p],[],[$p=>$bad]);}catch(InvalidArgumentException $x){$failed=true;}partial_check($failed,'Evidence allowed for '.$code);}
echo "Partial country evidence tests passed\n";
