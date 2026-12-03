<?php
declare(strict_types=1);require __DIR__.'/pipeline-claims.php';
function verify(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$d=catalog_v2_db();$d->beginTransaction();
try{
 $control=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();if($control['active_cycle']!==null)throw new RuntimeException('Test requires no active production cycle');
 $d->prepare("INSERT INTO pipeline_cycles(state,created_at) VALUES('play',?)")->execute([time()]);$cycle=(int)$d->lastInsertId();
 $ids=$d->query("SELECT id FROM games WHERE platform='mobile' ORDER BY id LIMIT 4")->fetchAll(PDO::FETCH_COLUMN);verify(count($ids)===4,'Need fixtures');
 $d->prepare('INSERT INTO pipeline_stages(cycle_id,provider,max_game_id) VALUES(?,?,?)')->execute([$cycle,'google_play',end($ids)]);
 $d->prepare('UPDATE pipeline_control SET active_cycle=?,paused=0 WHERE id=1')->execute([$cycle]);
 $a=pipeline_claim($cycle,'google_play',2);$b=pipeline_claim($cycle,'google_play',2);
 verify($a['state']==='claimed'&&$b['state']==='claimed','Not allocated');verify(!array_intersect(array_column($a['games'],'id'),array_column($b['games'],'id')),'Duplicate allocation');
 verify(pipeline_claim($cycle,'google_play',2)['state']==='drained','Unbounded scan');
 $calls=0;$apply=function(array $p,array $claimed)use(&$calls){$calls++;verify(count($claimed)===2,'Claim identities lost');return ['ok'=>true];};
 $result=pipeline_commit_claim($cycle,'google_play',$a['batch'],$a['lease_token'],['test'=>1],$apply);
 verify($result===pipeline_commit_claim($cycle,'google_play',$a['batch'],$a['lease_token'],['test'=>1],$apply)&&$calls===1,'Replay wrote again');
 try{pipeline_commit_claim($cycle,'google_play',$a['batch'],$a['lease_token'],['test'=>2],$apply);throw new LogicException('Conflict accepted');}catch(RuntimeException $expected){}
 $d->prepare('UPDATE pipeline_batches SET lease_until=0 WHERE id=?')->execute([$b['batch']]);$retry=pipeline_claim($cycle,'google_play',2);
 verify($retry['batch']===$b['batch']&&$retry['lease_token']!==$b['lease_token'],'Expired claim not reassigned');
 try{pipeline_commit_claim($cycle,'google_play',$b['batch'],$b['lease_token'],[], $apply);throw new LogicException('Stale claim accepted');}catch(RuntimeException $expected){}
 pipeline_commit_claim($cycle,'google_play',$retry['batch'],$retry['lease_token'],[], $apply);
 $d->exec('UPDATE pipeline_control SET paused=1 WHERE id=1');verify(pipeline_claim($cycle,'google_play',2)['state']==='paused','Pause ignored');
 echo json_encode(['ok'=>true,'disjoint_batches'=>true,'bounded_snapshot'=>true,'receipt_replay'=>true,'expired_lease_reclaim'=>true,'superseded_claim_rejected'=>true,'pause'=>true]),PHP_EOL;
}finally{$d->rollBack();}
verify((int)$d->query('SELECT COUNT(*) FROM pipeline_cycles')->fetchColumn()===0,'Test cycle escaped rollback');
