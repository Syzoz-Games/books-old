<?php
declare(strict_types=1);if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/checkpoint-queue-integration.php';$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
$request=json_decode(file_get_contents(__DIR__.'/fixtures/1.json'),true,512,JSON_THROW_ON_ERROR);$title='لعبة 🐉 中文 — Денежный поток';$at=time();
$d->beginTransaction();
try{
 $key=hash('sha256',implode(':',[$request['cycle'],$request['provider'],$request['batch'],$request['lease_token']]));
 $d->prepare('DELETE FROM pipeline_checkpoint_queue WHERE request_key=UNHEX(?)')->execute([$key]);
 $d->exec("UPDATE pipeline_batches SET state='leased',payload_hash=NULL,receipt=NULL,completed_at=NULL WHERE id=1");
 foreach($request['records'] as &$record){$record['metadata']['title']=$title;$record['play']['checked_at']=$at;}unset($record);
 $accepted=pipeline_accept_queued_play($request);if($accepted['state']!=='queued')throw new LogicException('Unicode intake not accepted');
 $q=$d->prepare('SELECT payload FROM pipeline_checkpoint_queue WHERE id=?');$q->execute([$accepted['queue_id']]);$stored=json_decode($q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);if($stored!==$request)throw new LogicException('Unicode payload changed');
 if(pipeline_drain_queued_play()['state']!=='committed')throw new LogicException('Unicode payload not drained');
 $q=$d->prepare('SELECT COUNT(*) FROM games WHERE title=?');$q->execute([$title]);if((int)$q->fetchColumn()!==50)throw new LogicException('Multilingual game data changed');
 if(pipeline_accept_queued_play(array_reverse($request,true))['state']!=='committed')throw new LogicException('Unicode replay changed identity');
 echo json_encode(['unicode_payload_preserved'=>true,'arabic_cjk_cyrillic_emoji'=>true,'canonical_games_verified'=>50,'reordered_replay'=>true,'all_changes_rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
