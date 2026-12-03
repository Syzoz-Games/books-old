<?php
declare(strict_types=1);require __DIR__.'/pipeline-protocol.php';
function issue_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();$d->beginTransaction();
try{
 $control=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();issue_check($control['active_cycle']===null,'Production cycle active');
 $d->prepare("INSERT INTO pipeline_cycles(state,created_at) VALUES('play',?)")->execute([time()]);$cycle=(int)$d->lastInsertId();$d->prepare('UPDATE pipeline_control SET active_cycle=?,paused=0 WHERE id=1')->execute([$cycle]);
 $max=(int)$d->query("SELECT MIN(id) FROM games WHERE platform='mobile'")->fetchColumn();$d->prepare("INSERT INTO pipeline_stages(cycle_id,provider,max_game_id) VALUES(?,'google_play',?)")->execute([$cycle,$max]);
 $claim=pipeline_claim($cycle,'google_play',1);$p=$claim['games'][0]['package'];$q=$d->prepare('SELECT * FROM catalog_cards WHERE package=?');$q->execute([$p]);$before=$q->fetch();
 $deferred=[$p=>['code'=>'play_non_game_category','category'=>'TOOLS','checked_at'=>time()]];
 $result=pipeline_submit_play($cycle,$claim['batch'],$claim['lease_token'],[],$deferred);issue_check($result['deferred_observations']===1,'Neutral outcome not audited');issue_check(pipeline_submit_play($cycle,$claim['batch'],$claim['lease_token'],[],$deferred)===$result,'Deferred replay changed');
 $q->execute([$p]);issue_check($q->fetch()===$before,'Deferred observation changed saved catalog');
 $q=$d->prepare("SELECT attempts FROM pipeline_observation_issues WHERE provider='google_play' AND game_id=?");$q->execute([$before['id']]);issue_check((int)$q->fetchColumn()===1,'Replay incremented issue attempts');
 issue_check(pipeline_stage_status($cycle,'google_play')['deferred_observations']===1,'Status hid unresolved observation');
 $rejected=false;try{pipeline_validate_outcomes('google_play',[$p],[],[$p=>['code'=>'provider_read_failed','checked_at'=>time()]]);}catch(InvalidArgumentException $e){$rejected=true;}issue_check($rejected,'Whole provider outage accepted as complete');
 pipeline_save_outcomes($d,$cycle,'google_play',[['id'=>$before['id'],'package'=>$p]],[$p],[]);$q->execute([$before['id']]);issue_check($q->fetchColumn()===false,'Successful observation did not clear old issue');
 echo json_encode(['ok'=>true,'neutral_preserves_catalog'=>true,'exact_replay'=>true,'issue_visible'=>true,'outage_retries'=>true,'recovery_clears_issue'=>true,'rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
