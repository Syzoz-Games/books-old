<?php
declare(strict_types=1);
// Read-only integration check against an explicitly supplied deployed MCP home.
if(PHP_SAPI!=='cli'||!getenv('SYZOZ_MCP_HOME'))throw new RuntimeException('Set SYZOZ_MCP_HOME for this read-only integration test.');
require rtrim(getenv('SYZOZ_MCP_HOME'),'/').'/public_html/chart/mcp-common.php';
$registry=mcp_tool_registry();$schema=$registry['niche_profile']['definition']['inputSchema']??null;
if(!$schema||mcp_validate((object)['group_id'=>'x','min_installs'=>1],$schema))throw new RuntimeException('Schema mismatch');
$d=mcp_db();$id=$d->query('SELECT LOWER(HEX(source_id)) FROM niche_families ORDER BY id LIMIT 1')->fetchColumn();if(!$id)throw new RuntimeException('A saved family is required');
$all=mcp_dispatch_tool('niche_profile',['group_id'=>$id]);$q=$d->prepare('SELECT COUNT(*) FROM niche_members nm JOIN niche_families nf ON nf.id=nm.family_id WHERE nf.source_id=UNHEX(?)');$q->execute([$id]);if((int)$q->fetchColumn()!==$all['total_games'])throw new RuntimeException('Complete membership mismatch');
$sum=0;foreach(['android','steam'] as $platform)$sum+=mcp_dispatch_tool('niche_profile',['group_id'=>$id,'platform'=>$platform])['total_games'];if($sum!==$all['total_games'])throw new RuntimeException('Platform breakdown mismatch');
$sum=0;foreach(['live','removed'] as $availability)$sum+=mcp_dispatch_tool('niche_profile',['group_id'=>$id,'availability'=>$availability])['total_games'];if($sum!==$all['total_games'])throw new RuntimeException('Availability breakdown mismatch');
foreach($all['breakdown'] as $r)if($r['reported_launches_7d']>$r['reported_launches_30d']||$r['reported_launches_30d']>$r['reported_launches_90d']||$r['reported_launches_90d']>$r['reported_release_dates']||$r['reported_release_dates']+$r['fallback_dates']+$r['missing_dates']!==$r['games'])throw new RuntimeException('Date coverage mismatch');
try{mcp_dispatch_tool('niche_profile',['group_id'=>'invalid']);throw new RuntimeException('Invalid id accepted');}catch(InvalidArgumentException $e){}
echo json_encode(['complete_membership'=>true,'platform_breakdown'=>true,'availability_breakdown'=>true,'date_coverage'=>true,'invalid_id_rejected'=>true,'unsupported_filter_rejected'=>true]),PHP_EOL;
