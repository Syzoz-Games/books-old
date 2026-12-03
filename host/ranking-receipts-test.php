<?php
declare(strict_types=1);require __DIR__.'/pipeline-protocol.php';
function ranking_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();$before=(int)$d->query('SELECT COUNT(*) FROM store_rankings')->fetchColumn();$d->beginTransaction();
try{
 $control=$d->query('SELECT * FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch();ranking_check($control['active_cycle']===null,'Production cycle active');$d->prepare("INSERT INTO pipeline_cycles(state,created_at) VALUES('steam',?)")->execute([time()]);$cycle=(int)$d->lastInsertId();$d->prepare('UPDATE pipeline_control SET active_cycle=?,paused=0 WHERE id=1')->execute([$cycle]);$d->prepare("INSERT INTO pipeline_stages(cycle_id,provider,max_game_id) VALUES(?,'steam',0)")->execute([$cycle]);
 $package=$d->query("SELECT package FROM games WHERE platform='windows' ORDER BY id LIMIT 1")->fetchColumn();ranking_check(is_string($package),'No Steam fixture');
 foreach(['popularwishlistfile','popularnewrelisesfile','popularetopsellerfile'] as $index=>$list){
  $snapshot=['list'=>$list,'checked_at'=>time(),'complete'=>true,'expected_rows'=>1,'source_total'=>1,'source_app_rows'=>1,'excluded'=>[],'entries'=>[['package'=>$package,'position'=>1]]];
  $bad=$snapshot;$bad['source_app_rows']=2;$rejected=false;try{pipeline_validate_ranking_audit($bad);}catch(InvalidArgumentException $e){$rejected=true;}ranking_check($rejected,'Incomplete source audit accepted');
  $receipt=pipeline_publish_ranking($cycle,$snapshot);ranking_check(pipeline_publish_ranking($cycle,$snapshot)===$receipt,'Ranking replay changed');
  $q=$d->prepare("SELECT rankings_done FROM pipeline_stages WHERE cycle_id=? AND provider='steam'");$q->execute([$cycle]);ranking_check((bool)$q->fetchColumn()===($index===2),'All-list gate incorrect');
 }
 echo json_encode(['ok'=>true,'canonical_publication'=>true,'exact_replay'=>true,'all_three_gate'=>true]),PHP_EOL;
}finally{$d->rollBack();}
ranking_check((int)$d->query('SELECT COUNT(*) FROM store_rankings')->fetchColumn()===$before,'Ranking test changed saved lists');
