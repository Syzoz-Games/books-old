<?php
require __DIR__.'/site/mcp-common.php';
$registry=mcp_tool_registry();
foreach(['search_games','trend_candidates','competitor_candidates'] as $name){if(!isset($registry[$name]['definition']['inputSchema']['properties']['countries']))throw new Exception('Missing country schema: '.$name);}
if(!in_array('countries',$registry['filter_options']['definition']['inputSchema']['properties']['kind']['enum'],true))throw new Exception('Country options unavailable');
foreach([[],'US','US,BR','none'] as $case){$raw=is_array($case)?$case:explode(',',$case);if(mcp_country_param($raw)!==implode(',',$raw))throw new Exception('Country mapping changed');}
foreach([null,'US',[1],['US','all'],['US,BR'],['us']] as $bad){try{mcp_country_param($bad);throw new Exception('Invalid country argument accepted');}catch(InvalidArgumentException $e){}}
if(mcp_validate((object)['countries'=>['US','US']],$registry['search_games']['definition']['inputSchema']))throw new Exception('Duplicate country schema accepted');
echo "Country tool schemas, options, shared argument mapping and validation passed\n";
