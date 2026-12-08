<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require __DIR__.'/pipeline-control-state.php';
require __DIR__.'/portal/app/pipeline-control.php';
$db=catalog_v2_db();
// These connection-local shadows make it impossible for this test to pause the live cycle.
$db->exec('CREATE TEMPORARY TABLE pipeline_control(id INT PRIMARY KEY,active_cycle BIGINT NULL,paused INT)');
$db->exec('CREATE TEMPORARY TABLE pipeline_cycles(id BIGINT PRIMARY KEY,state VARCHAR(16))');
$db->exec('CREATE TEMPORARY TABLE pipeline_runs(cycle_id BIGINT,ticket_hash VARCHAR(64),run_id VARCHAR(30))');
$db->exec("INSERT INTO pipeline_cycles VALUES(123,'play')");
$db->exec("INSERT INTO pipeline_control VALUES(1,123,0)");
$db->exec("INSERT INTO pipeline_runs VALUES(123,'fixture-ticket','456')");
function control_check(bool $ok,string $why):void {if(!$ok)throw new LogicException($why);}
$originalRuns=$db->query('SELECT * FROM pipeline_runs')->fetchAll();
$originalCycles=$db->query('SELECT * FROM pipeline_cycles')->fetchAll();
$pause=management_pipeline_action($db,['action'=>'pause']);
control_check($pause['changed']&&$pause['paused']&&$pause['active_cycle']===123&&$pause['next_step']==='paused','Pause contract');
control_check(!$pause['github_jobs_cancelled']&&$pause['checkpoints_preserved'],'Pause wrongly claims cancellation/reset');
control_check(!management_pipeline_action($db,['action'=>'pause'])['changed'],'Pause retry not idempotent');
$resume=management_pipeline_action($db,['action'=>'resume']);
control_check($resume['changed']&&!$resume['paused']&&$resume['active_cycle']===123&&$resume['next_step']==='resume_cycle','Resume contract');
control_check(!management_pipeline_action($db,['action'=>'resume'])['changed'],'Resume retry not idempotent');
control_check($db->query('SELECT * FROM pipeline_runs')->fetchAll()===$originalRuns,'Ticket/run changed');
control_check($db->query('SELECT * FROM pipeline_cycles')->fetchAll()===$originalCycles,'Cycle changed');
foreach([[],['action'=>'reset'],['action'=>'run'],['action'=>'stop'],['action'=>'resume','provider'=>'steam'],['action'=>'pause','cycle'=>124],['action'=>true],['pause']] as $bad){
    $before=$db->query('SELECT * FROM pipeline_control')->fetchAll();
    try{management_pipeline_action($db,$bad);throw new LogicException('Invalid action accepted');}catch(InvalidArgumentException $expected){}
    control_check($db->query('SELECT * FROM pipeline_control')->fetchAll()===$before,'Invalid action mutated control');
}
$db->exec('UPDATE pipeline_control SET active_cycle=NULL,paused=1');
control_check(management_pipeline_action($db,['action'=>'resume'])['next_step']==='start_cycle','Idle resume did not defer next cycle to scheduler');
control_check((int)$db->query('SELECT COUNT(*) FROM pipeline_cycles')->fetchColumn()===1,'Web action created cycle');
$db->exec('UPDATE pipeline_control SET active_cycle=999,paused=1');
try{management_pipeline_action($db,['action'=>'resume']);throw new LogicException('Missing cycle resumed');}catch(DomainException $expected){}
control_check((int)$db->query('SELECT paused FROM pipeline_control')->fetchColumn()===1,'Invalid resume mutated control');
$db->exec('UPDATE pipeline_control SET active_cycle=123,paused=0');
try{pipeline_supersede_paused_cycle($db,123);throw new LogicException('Running cycle replaced');}catch(DomainException $expected){}
$db->exec('UPDATE pipeline_control SET paused=1');
try{pipeline_supersede_paused_cycle($db,999);throw new LogicException('Wrong cycle replaced');}catch(DomainException $expected){}
control_check(pipeline_supersede_paused_cycle($db,123)['state']==='superseded','Paused replacement failed');
control_check(pipeline_supersede_paused_cycle($db,123)['state']==='superseded','Replacement replay failed');
control_check($db->query('SELECT active_cycle FROM pipeline_control')->fetchColumn()===null,'Old cycle remains active');
control_check($db->query('SELECT * FROM pipeline_runs')->fetchAll()===$originalRuns,'Replacement deleted old receipts');
control_check((int)$db->query('SELECT paused FROM pipeline_control')->fetchColumn()===1,'Replacement resumed dispatch');
$db->exec('DELETE FROM pipeline_control');
try{management_pipeline_action($db,['action'=>'pause']);throw new LogicException('Missing control accepted');}catch(DomainException $expected){}
echo json_encode(['ok'=>true,'temporary_tables_only'=>true,'pause_resume'=>true,'idempotent'=>true,'checkpoints_preserved'=>true,'no_dispatch_or_reset'=>true,'invalid_actions_rejected'=>true,'missing_state_fails_closed'=>true]),PHP_EOL;
