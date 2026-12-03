<?php
declare(strict_types=1);
require_once __DIR__.'/site/mcp-analytics-tools.php';
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$now=1800000000;$day=86400;
$zero=mcp_analytics_summarize([['observed_at'=>$now-$day,'total'=>0],['observed_at'=>$now,'total'=>0]],30,$now);
check($zero['summary']['net_change']===0&&$zero['points'][1]['average_daily_change']===0.0,'Zero counts preserved');
check($zero['points'][0]['baseline']&&$zero['points'][0]['change']===null,'First sample is baseline');
$gap=mcp_analytics_summarize([['observed_at'=>$now-4*$day,'total'=>10],['observed_at'=>$now,'total'=>18]],30,$now);
check(count($gap['points'])===2&&$gap['summary']['average_daily_change']===2.0&&$gap['summary']['observed_days']===4.0,'Actual gap duration, no invented samples');
$reset=mcp_analytics_summarize([['observed_at'=>$now-$day,'total'=>10],['observed_at'=>$now,'total'=>9]],30,$now);
check($reset['summary']['net_change']===null&&$reset['points'][1]['correction']&&$reset['points'][1]['baseline'],'Correction is not negative acquisition');
$source=mcp_analytics_summarize([['observed_at'=>$now-$day,'total'=>10,'source'=>'a'],['observed_at'=>$now,'total'=>100,'source'=>'b']],30,$now);
check($source['summary']['contains_source_change']&&$source['summary']['net_change']===null&&$source['points'][1]['change']===null,'Source switches do not invent growth');
$missing=mcp_analytics_summarize([],30,$now);check($missing['summary']['missing_history']&&$missing['summary']['net_change']===null,'Missing not zero');
$window=mcp_analytics_summarize([['observed_at'=>$now-40*$day,'total'=>1],['observed_at'=>$now+1,'total'=>5]],30,$now);check(count($window['points'])===0,'Window excludes old and future samples');
foreach([fn()=>mcp_analytics_int(1000,1,100),fn()=>mcp_analytics_metric('profit'),fn()=>mcp_analytics_package("x'; DROP TABLE games;")] as $bad){try{$bad();throw new RuntimeException('Invalid input passed');}catch(InvalidArgumentException $e){}}
check(count(mcp_analytics_tool_definitions())===5,'Definitions do not require database');
echo json_encode(['ok'=>true,'checks'=>['zero','baseline','gaps','corrections','source_change','missing','window','bounds','definitions_without_db']])."\n";

$game=['availability'=>'removed','rating_count'=>0,'rating_checked_at'=>$now,'installs_checked_at'=>$now,'availability_checked_at'=>$now,'first_build_date'=>true,'release_ts'=>$now];
$d=mcp_analytics_diagnostics($game,$missing,$now,7);$codes=array_column($d,'code');check(in_array('listing_removed',$codes)&&in_array('history_missing',$codes)&&in_array('release_date_proxy',$codes),'Report evidence diagnostics');check(!in_array('rating_count_unknown',$codes),'Zero ratings not missing');
$d=mcp_analytics_diagnostics(['rating_count'=>null,'rating_checked_at'=>$now-8*$day,'installs_checked_at'=>null],$source,$now,7);$codes=array_column($d,'code');check(in_array('rating_count_unknown',$codes)&&in_array('observation_older_than_threshold',$codes)&&in_array('timestamp_missing',$codes)&&in_array('history_source_changed',$codes),'Freshness and reset diagnostics');
echo json_encode(['research_diagnostics'=>true])."\n";
