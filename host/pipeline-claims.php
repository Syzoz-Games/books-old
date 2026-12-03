<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';require_once __DIR__.'/transactions.php';
function pipeline_provider(string $provider):string {
 return match($provider){'google_play'=>'mobile','steam'=>'windows',default=>throw new InvalidArgumentException('Invalid provider')};
}
/** The short control lock serializes allocation only, never network fetches. */
function pipeline_claim(int $cycle,string $provider,int $limit=50,int $leaseSeconds=600):array {
 $platform=pipeline_provider($provider);
 if($cycle<1||$limit<1||$limit>100||$leaseSeconds<30||$leaseSeconds>1800)throw new InvalidArgumentException('Invalid claim bounds');
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$cycle,$provider,$platform,$limit,$leaseSeconds){
  $q=$d->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1 FOR UPDATE');$control=$q->fetch();
  if(!$control||(int)$control['paused'])return ['state'=>'paused'];
  if((int)$control['active_cycle']!==$cycle)throw new RuntimeException('Inactive cycle');
  $q=$d->prepare('SELECT state FROM pipeline_cycles WHERE id=?');$q->execute([$cycle]);$expected=$provider==='google_play'?'play':'steam';if($q->fetchColumn()!==$expected)throw new RuntimeException('Inactive provider stage');
  $q=$d->prepare('SELECT * FROM pipeline_stages WHERE cycle_id=? AND provider=? FOR UPDATE');$q->execute([$cycle,$provider]);$stage=$q->fetch();if(!$stage)throw new RuntimeException('Missing provider stage');
  $now=time();$token=bin2hex(random_bytes(32));
  $q=$d->prepare("SELECT id,game_ids FROM pipeline_batches WHERE cycle_id=? AND provider=? AND state='leased' AND lease_until<=? ORDER BY lease_until,id LIMIT 1 FOR UPDATE");$q->execute([$cycle,$provider,$now]);$batch=$q->fetch();
  if($batch){$ids=json_decode($batch['game_ids'],true,512,JSON_THROW_ON_ERROR);$id=(int)$batch['id'];$d->prepare('UPDATE pipeline_batches SET lease_token=?,lease_until=?,attempts=attempts+1 WHERE id=?')->execute([$token,$now+$leaseSeconds,$id]);}
  else {
   if((int)$stage['scan_done'])return ['state'=>'drained'];
   $q=$d->prepare("SELECT id FROM games WHERE platform=? AND id>? AND id<=? ORDER BY id LIMIT $limit");$q->execute([$platform,$stage['cursor_id'],$stage['max_game_id']]);$ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
   if(!$ids){$d->prepare('UPDATE pipeline_stages SET scan_done=1 WHERE cycle_id=? AND provider=?')->execute([$cycle,$provider]);return ['state'=>'drained'];}
   $d->prepare('INSERT INTO pipeline_batches(cycle_id,provider,game_ids,lease_token,lease_until) VALUES(?,?,?,?,?)')->execute([$cycle,$provider,json_encode($ids,JSON_THROW_ON_ERROR),$token,$now+$leaseSeconds]);$id=(int)$d->lastInsertId();
   $d->prepare('UPDATE pipeline_stages SET cursor_id=? WHERE cycle_id=? AND provider=?')->execute([end($ids),$cycle,$provider]);
  }
  $marks=implode(',',array_fill(0,count($ids),'?'));$q=$d->prepare("SELECT id,package,availability FROM games WHERE id IN ($marks) ORDER BY id");$q->execute($ids);$games=$q->fetchAll();
  if(count($games)!==count($ids))throw new RuntimeException('Claimed game disappeared');
  if($provider==='google_play'){
   $q=$d->prepare("SELECT game_id,market_code FROM game_market_ratings WHERE game_id IN ($marks) AND market_code<>'US' AND (checked_at IS NULL OR checked_at<=?) ORDER BY game_id,market_code");$q->execute([...$ids,$now-21600]);$due=[];foreach($q as $market)$due[(int)$market['game_id']][]=$market['market_code'];
   foreach($games as &$game)if(isset($due[(int)$game['id']]))$game['market_codes']=$due[(int)$game['id']];unset($game);
  }
  return ['state'=>'claimed','cycle'=>$cycle,'provider'=>$provider,'batch'=>$id,'lease_token'=>$token,'lease_until'=>$now+$leaseSeconds,'games'=>$games];
 });
}
/** Called with canonical writes in the same transaction. Exact retry returns the stored result. */
function pipeline_commit_claim(int $cycle,string $provider,int $batch,string $token,array $payload,Closure $apply):array {
 pipeline_provider($provider);if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new InvalidArgumentException('Invalid lease token');
 $hash=hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));$d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$cycle,$provider,$batch,$token,$payload,$hash,$apply){
  $q=$d->prepare('SELECT * FROM pipeline_batches WHERE id=? AND cycle_id=? AND provider=? FOR UPDATE');$q->execute([$batch,$cycle,$provider]);$row=$q->fetch();
  if(!$row||!hash_equals($row['lease_token'],$token))throw new RuntimeException('Unknown or superseded claim');
  if($row['state']==='done'){if(!hash_equals($row['payload_hash'],$hash))throw new RuntimeException('Conflicting claim replay');return json_decode($row['receipt'],true,512,JSON_THROW_ON_ERROR);}
  // An expired lease remains usable until another worker actually reclaims it.
  $ids=json_decode($row['game_ids'],true,512,JSON_THROW_ON_ERROR);$result=$apply($payload,$ids);
  if(!is_array($result))throw new RuntimeException('Invalid batch result');
  $d->prepare("UPDATE pipeline_batches SET state='done',payload_hash=?,receipt=?,completed_at=? WHERE id=?")->execute([$hash,json_encode($result,JSON_THROW_ON_ERROR),time(),$batch]);return $result;
 });
}
