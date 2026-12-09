<?php
declare(strict_types=1);
require __DIR__.'/portal/app/pipeline-status.php';
final class ReadAuditPDO extends PDO {
 public array $reads=[];
 public function prepare(string $query,array $options=[]):PDOStatement|false {if(!str_starts_with($query,'SELECT '))throw new LogicException('Status attempted a mutation');$this->reads[]=$query;return parent::prepare($query,$options);}
}
function check_portal(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
$d=new ReadAuditPDO('sqlite::memory:');$d->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
foreach([
 'pipeline_control'=>'id INT,active_cycle INT,paused INT',
 'pipeline_cycles'=>'id INT,state TEXT,created_at INT,completed_at INT',
 'pipeline_stages'=>'cycle_id INT,provider TEXT,scan_done INT,cursor_id INT,max_game_id INT',
 'pipeline_discovery_plans'=>'cycle_id INT,provider TEXT,page_count INT',
 'pipeline_discovery_pages'=>'cycle_id INT,provider TEXT,processed INT,total_items INT',
 'pipeline_batches'=>'cycle_id INT,provider TEXT,state TEXT',
 'pipeline_observation_issues'=>'cycle_id INT,provider TEXT',
 'pipeline_runs'=>'cycle_id INT,provider TEXT,expected_sha TEXT,run_id TEXT,run_attempt INT,dispatched_at INT',
 'pipeline_ranking_receipts'=>'cycle_id INT',
 'pipeline_owner_runs'=>'cycle_id INT,state TEXT,next_page INT,observed_rows INT,updated_rows INT',
 'pipeline_index_runs'=>'cycle_id INT,state TEXT,captured_at INT,completed_at INT',
 'pipeline_index_items'=>'cycle_id INT',
 'install_history_state'=>'game_id INT,growth_refresh_at INT'
] as $table=>$columns)$d->exec("CREATE TABLE $table($columns)");
$d->exec('INSERT INTO pipeline_control VALUES(1,NULL,1)');$r=management_pipeline_status($d);check_portal($r['paused']&&$r['cycle']===null&&$r['stages']['google_play']['state']==='pending','Idle state');
$d->exec("INSERT INTO pipeline_cycles VALUES(47,'play',1000,NULL); UPDATE pipeline_control SET active_cycle=47,paused=0; INSERT INTO pipeline_stages VALUES(47,'google_play',0,100000,1500000); INSERT INTO pipeline_discovery_plans VALUES(47,'google_play',88105); INSERT INTO pipeline_discovery_pages VALUES(47,'google_play',39,39),(47,'google_play',25,50); INSERT INTO pipeline_batches VALUES(47,'google_play','done'),(47,'google_play','done'),(47,'google_play','leased'); INSERT INTO pipeline_observation_issues VALUES(47,'google_play'); INSERT INTO pipeline_runs VALUES(47,'google_play','fixture-sha','47161592168',1,1000)");
$r=management_pipeline_status($d);$play=$r['stages']['google_play'];check_portal(!$r['paused']&&$r['cycle']['id']===47&&$play['state']==='running','Active cycle');check_portal($play['discovery']===['pages_total'=>88105,'pages_started'=>2,'pages_done'=>1,'identities_processed'=>64],'Discovery aggregation');check_portal($play['refresh']['batches_done']===2&&$play['refresh']['batches_pending']===1&&$play['refresh']['ids_scanned']===100000,'Batch/cursor separation');check_portal($play['deferred_observations']===1,'Deferred observations visible');check_portal($play['run']['url']==='https://github.com/Syzoz-Games/books-old/actions/runs/47161592168','Safe canonical run link');
check_portal($play['delivery']['mode']==='legacy'&&$play['delivery']['collectors']===null,'Legacy installation without artifact tables');
$d->exec('CREATE TABLE pipeline_artifact_slots(cycle_id INT,provider TEXT,slot INT,state TEXT,artifact_id INT,updated_at INT,PRIMARY KEY(cycle_id,provider,slot))');
for($slot=0;$slot<60;$slot++)$d->exec("INSERT INTO pipeline_artifact_slots VALUES(47,'google_play',$slot,'pending',NULL,1000)");
$d->exec("UPDATE pipeline_artifact_slots SET state='done' WHERE slot=0; UPDATE pipeline_artifact_slots SET state='applying' WHERE slot=1");
$delivery=management_pipeline_status($d)['stages']['google_play']['delivery'];
check_portal($delivery['mode']==='artifact'&&!$delivery['receipts_observed']&&$delivery['observed_at']===null,'Old imported result is not evidence of a complete upload scan');
check_portal($delivery['collectors']['assigned']===60&&$delivery['collectors']['applied']===1&&$delivery['collectors']['applying']===1,'Save progress remains visible before upload scan');
check_portal($delivery['collectors']['received']===null&&$delivery['collectors']['queued']===null&&$delivery['collectors']['awaiting_results']===null,'Unknown receipt coverage shown as zero');
$d->exec('CREATE TABLE pipeline_artifact_observations(cycle_id INT,provider TEXT,checked_at INT,PRIMARY KEY(cycle_id,provider))');
$d->exec("UPDATE pipeline_artifact_slots SET artifact_id=111 WHERE slot=2; INSERT INTO pipeline_artifact_slots VALUES(99,'google_play',0,'done',999,9999)");
check_portal(management_pipeline_status($d)['stages']['google_play']['delivery']['collectors']['received']===null,'Partial receipt write must not authorize scan counts');
$d->exec("INSERT INTO pipeline_artifact_observations VALUES(47,'google_play',1100),(99,'google_play',9999)");
$r=management_pipeline_status($d);$delivery=$r['stages']['google_play']['delivery'];
check_portal($delivery['receipts_observed']&&$delivery['observed_at']===1100,'Complete scan observation timestamp missing');
check_portal($delivery['collectors']===['expected'=>60,'assigned'=>60,'received'=>3,'queued'=>1,'applying'=>1,'applied'=>1,'awaiting_results'=>57],'Collector/result state counts or cycle isolation incorrect');
check_portal($r['stages']['steam']['delivery']['collectors']['assigned']===0&&$r['stages']['steam']['delivery']['collectors']['received']===null,'Future Steam collectors invented');
check_portal($r['stages']['google_play']['refresh']['batches_pending']===1,'Reserved batches conflated with collectors');
$d->exec("INSERT INTO pipeline_artifact_slots VALUES(47,'steam',0,'done',200,1200),(47,'steam',60,'pending',201,1201); INSERT INTO pipeline_artifact_observations VALUES(47,'steam',1202)");
$steam=management_pipeline_status($d)['stages']['steam']['delivery'];
check_portal($steam['collectors']['assigned']===1&&$steam['collectors']['applied']===1&&$steam['ranking_result']['assigned']===1&&$steam['ranking_result']['queued']===1,'Ranking result counted as 61st collector');
$fresh=management_pipeline_status($d,['state'=>'retry_backoff','run_conclusion'=>'failure','last_checked_at'=>999]);check_portal($fresh['controller']['state']==='running'&&!isset($fresh['controller']['run_conclusion']),'New run supersedes previous retry report');
$pending=management_pipeline_status($d,['state'=>'retry_backoff','run_conclusion'=>'failure','last_checked_at'=>1001]);check_portal($pending['controller']['state']==='retry_backoff','Current run failure remains visible');
$d->exec("UPDATE pipeline_control SET paused=1; UPDATE pipeline_runs SET run_id='javascript:alert(1)'");$r=management_pipeline_status($d);check_portal($r['paused']&&$r['stages']['google_play']['state']==='running'&&$r['stages']['google_play']['run']['url']===null,'Paused state retains stage; invalid link suppressed');
$d->exec("UPDATE pipeline_control SET paused=0; UPDATE pipeline_cycles SET state='steam'; INSERT INTO pipeline_ranking_receipts VALUES(47),(47),(47); INSERT INTO pipeline_owner_runs VALUES(47,'done',55,50000,45000)");$r=management_pipeline_status($d);check_portal($r['stages']['google_play']['state']==='done'&&$r['stages']['steam']['state']==='running'&&$r['stages']['steam']['rankings']['completed']===3,'Steam stage');
$d->exec("UPDATE pipeline_cycles SET state='index'; INSERT INTO pipeline_index_runs VALUES(47,'pending',2000,NULL); INSERT INTO pipeline_index_items VALUES(47),(47)");$r=management_pipeline_status($d);check_portal($r['stages']['index']['pending_items']===2&&$r['stages']['index']['state']==='running','Index pending');
$d->exec('DELETE FROM pipeline_index_items; INSERT INTO install_history_state VALUES(1,1999),(2,2000),(3,2001)');
$r=management_pipeline_status($d);check_portal($r['stages']['index']['pending_items']===2&&$r['stages']['index']['search_pending']===0&&$r['stages']['index']['growth_pending']===2,'Growth backlog hidden or newer work counted');
$d->exec("UPDATE pipeline_cycles SET state='done',completed_at=3000; UPDATE pipeline_control SET active_cycle=NULL; UPDATE pipeline_index_runs SET state='ready',completed_at=3000; DELETE FROM pipeline_index_items");$r=management_pipeline_status($d);check_portal($r['active_cycle']===null&&$r['cycle']['id']===47&&$r['stages']['index']['state']==='done','Latest completed cycle');
check_portal(!isset($r['stages']['steam']['owners']),'Retired ownership lane displayed');
foreach($d->reads as $sql){check_portal(!str_contains($sql,'pipeline_owner_runs'),'Retired ownership state queried');check_portal(!str_contains($sql,'SELECT *'),'No wildcard document reads');check_portal(!preg_match('/\bFROM (games|catalog_cards|store_details)\b/',$sql),'No game document reads');}
$d->exec("UPDATE pipeline_cycles SET state='superseded'; UPDATE pipeline_control SET paused=1");$r=management_pipeline_status($d);check_portal($r['cycle']['state']==='superseded'&&$r['active_cycle']===null&&$r['paused'],'Preserved replaced cycle broke paused status');
$dir=sys_get_temp_dir().'/portal-status-'.bin2hex(random_bytes(6));mkdir($dir);
try{file_put_contents($dir.'/pipeline-controller-last.log',json_encode(['state'=>'retry_backoff','conclusion'=>'failure','ticket'=>'DO_NOT_EXPOSE','exception'=>'secret path']));$report=management_pipeline_controller_report($dir);check_portal($report['state']==='retry_backoff'&&$report['run_conclusion']==='failure'&&!str_contains(json_encode($report),'DO_NOT_EXPOSE')&&!array_key_exists('exception',$report),'Log projection redaction');file_put_contents($dir.'/pipeline-controller-last.log',json_encode(['state'=>'importing','waiting_artifacts'=>12,'newly_applied'=>[0,1],'retry_state'=>'retrying_failed_jobs','input_hash'=>'PRIVATE']));$report=management_pipeline_controller_report($dir);check_portal($report['state']==='importing'&&$report['waiting_artifacts']===12&&$report['applied_this_tick']===2&&$report['retry_state']==='retrying_failed_jobs'&&!isset($report['input_hash']),'Artifact queue diagnostics projection');file_put_contents($dir.'/pipeline-controller-last.log',json_encode(['state'=>'import_error','import_error'=>'PRIVATE signed URL']));$report=management_pipeline_controller_report($dir);check_portal($report['state']==='import_error'&&!isset($report['import_error']),'Import failure reported without raw details');file_put_contents($dir.'/pipeline-controller-last.log',str_repeat('x',9000));check_portal(management_pipeline_controller_report($dir)['state']==='unavailable','Oversized log bounded');}finally{unlink($dir.'/pipeline-controller-last.log');rmdir($dir);}
echo "Portal status: isolated read-only aggregates, stage transitions, pause, links, nulls and log redaction passed\n";
