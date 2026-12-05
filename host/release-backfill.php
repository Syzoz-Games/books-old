<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/transactions.php';
require_once __DIR__.'/appstorespy-checks.php';

function release_backfill_paused(PDO $d):void {
 if((int)$d->query('SELECT paused FROM pipeline_control WHERE id=1'.($d->inTransaction()?' FOR UPDATE':''))->fetchColumn()!==1)throw new DomainException('Pause the catalog loop before release maintenance');
}
function release_backfill_status(PDO $d,int $run):array {
 $q=$d->prepare('SELECT * FROM release_backfill_runs WHERE id=?');$q->execute([$run]);$r=$q->fetch();
 if(!$r)throw new InvalidArgumentException('Unknown release run');
 $q=$d->prepare('SELECT state,COUNT(*) n FROM release_backfill_items WHERE run_id=? GROUP BY state');$q->execute([$run]);$counts=[];
 foreach($q as $row)$counts[$row['state']]=(int)$row['n'];
 $pending=array_sum(array_intersect_key($counts,array_flip(['pending','retry','leased'])));
 return ['run'=>$run,'state'=>$pending?'active':'completed','total'=>(int)$r['total'],'pending'=>$pending,'counts'=>$counts,'scope'=>'all_saved_google_play_games'];
}
/** Only release columns and provenance are changed, including removed games. */
function release_backfill_write_date(PDO $d,int $id,array $check):bool {
 spy_validate_check($check);
 if($check['state']!=='found'||!isset($check['release']))throw new InvalidArgumentException('Verified date required');
 $q=$d->prepare("SELECT store_release_checked_at,platform FROM games WHERE id=? FOR UPDATE");$q->execute([$id]);$g=$q->fetch();
 if(!$g||$g['platform']!=='mobile')throw new InvalidArgumentException('Unknown Google Play game');
 if((int)($g['store_release_checked_at']??0)>$check['checked_at'])return false;
 $ts=$check['release']['release_ts'];
 $d->prepare("UPDATE games SET store_release_ts=?,release_ts=?,release_basis='store',store_release_checked_at=? WHERE id=?")->execute([$ts,$ts,$check['checked_at'],$id]);
 $d->prepare("INSERT INTO play_release_sources(game_id,source) VALUES(?,'appstorespy') ON DUPLICATE KEY UPDATE source=VALUES(source)")->execute([$id]);
 return true;
}
function release_backfill_request(array $request):array {
 $d=catalog_v2_db();release_backfill_paused($d);$action=$request['action']??null;
 if($action==='prepare')return v2_atomic($d,function()use($d,$request){
  $d->query('SELECT paused FROM pipeline_control WHERE id=1 FOR UPDATE');release_backfill_paused($d);
  $fresh=$request['new_run']??false;if(!is_bool($fresh))throw new InvalidArgumentException('Invalid new run flag');
  $latest=$d->query('SELECT id,state FROM release_backfill_runs ORDER BY id DESC LIMIT 1 FOR UPDATE')->fetch();
  if($latest&&(!$fresh||$latest['state']==='active'))return ['run'=>(int)$latest['id'],'workers'=>60,'resumed'=>true];
  $max=(int)$d->query("SELECT COALESCE(MAX(id),0) FROM games WHERE platform='mobile'")->fetchColumn();
  $d->prepare('INSERT INTO release_backfill_runs(created_at,max_game_id) VALUES(?,?)')->execute([time(),$max]);$run=(int)$d->lastInsertId();
  $valid="CHAR_LENGTH(package)<=250 AND package REGEXP '^[A-Za-z0-9_]+([.][A-Za-z0-9_]+)+$'";
  $q=$d->prepare("INSERT INTO release_backfill_items(run_id,game_id,worker_slot,state,reason) SELECT ?,id,MOD(CRC32(package),60),IF($valid,'pending','excluded'),IF($valid,NULL,'invalid_package') FROM games WHERE platform='mobile' AND id<=?");$q->execute([$run,$max]);$total=$q->rowCount();
  $d->prepare('UPDATE release_backfill_runs SET total=? WHERE id=?')->execute([$total,$run]);
  return ['run'=>$run,'workers'=>60,'total'=>$total,'resumed'=>false];
 });
 $run=$request['run']??null;if(!is_int($run)||$run<1)throw new InvalidArgumentException('Invalid release run');
 if($action==='status')return release_backfill_status($d,$run);
 if($action==='finish')return v2_atomic($d,function()use($d,$run){
  release_backfill_paused($d);$s=release_backfill_status($d,$run);
  if($s['pending']===0)$d->prepare("UPDATE release_backfill_runs SET state='completed',completed_at=COALESCE(completed_at,?) WHERE id=?")->execute([time(),$run]);
  return $s;
 });
 $slot=$request['slot']??null;if(!is_int($slot)||$slot<0||$slot>=60)throw new InvalidArgumentException('Invalid release slot');
 $batch=$request['batch_size']??10;
 if(!is_int($batch)||$batch<1||$batch>50)throw new InvalidArgumentException('Invalid release batch size');
 if($action==='claim')return v2_atomic($d,function()use($d,$run,$slot,$batch){
  release_backfill_paused($d);$q=$d->prepare('SELECT state FROM release_backfill_runs WHERE id=?');$q->execute([$run]);if($q->fetchColumn()===false)throw new InvalidArgumentException('Unknown release run');
  $now=time();
  $d->prepare("UPDATE release_backfill_items SET state='retry',next_at=? WHERE run_id=? AND worker_slot=? AND state='leased' AND lease_until<=?")->execute([$now,$run,$slot,$now]);
  // Equality on state lets release_ready satisfy both due-time filtering and
  // ordering. Reserve room for fresh work so permanent transient errors cannot
  // starve the rest of this partition; retries remain durable without a cap.
  $take=function(string $state,int $limit)use($d,$run,$slot,$now):array{
   if($limit<1)return [];
   $q=$d->prepare("SELECT i.game_id,g.package FROM release_backfill_items i JOIN games g ON g.id=i.game_id WHERE i.run_id=? AND i.worker_slot=? AND i.state=? AND i.next_at<=? ORDER BY i.next_at,i.game_id LIMIT ".$limit." FOR UPDATE");
   $q->execute([$run,$slot,$state,$now]);return $q->fetchAll();
  };
  $retries=$take('retry',$batch);$rows=array_slice($retries,0,max(1,intdiv($batch,5)));
  $rows=array_merge($rows,$take('pending',$batch-count($rows)));
  $seen=array_flip(array_column($rows,'game_id'));
  foreach($retries as $row){if(count($rows)>=$batch)break;if(!isset($seen[$row['game_id']]))$rows[]=$row;}
  if(!$rows){
   $q=$d->prepare("SELECT COUNT(*) n,MIN(IF(state='leased',lease_until,next_at)) next_at FROM release_backfill_items WHERE run_id=? AND worker_slot=? AND state IN ('pending','retry','leased')");$q->execute([$run,$slot]);$pending=$q->fetch();
   return ['state'=>(int)$pending['n']?'waiting':'done','wait_seconds'=>max(1,min(30,(int)($pending['next_at']??$now+30)-$now))];
  }
  $token=bin2hex(random_bytes(32));$ids=array_column($rows,'game_id');
  $d->prepare("UPDATE release_backfill_items SET state='leased',lease_token=?,lease_until=?,result_hash=NULL,attempts=attempts+1 WHERE run_id=? AND game_id IN (".implode(',',array_fill(0,count($ids),'?')).')')->execute([$token,$now+600,$run,...$ids]);
  return ['state'=>'leased','lease_token'=>$token,'packages'=>array_column($rows,'package')];
 });
 if($action!=='submit')throw new InvalidArgumentException('Unknown release operation');
 $token=$request['lease_token']??null;$results=$request['results']??null;$delay=$request['retry_after']??15;
 if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)||!is_array($results)||!$results||array_is_list($results)||count($results)>50||!is_int($delay)||$delay<1||$delay>86400)throw new InvalidArgumentException('Invalid release submission');
 foreach($results as $p=>$check){if(!is_string($p)||!is_array($check))throw new InvalidArgumentException('Invalid release result');spy_validate_check($check);if($check['state']==='found'&&!isset($check['release']))throw new InvalidArgumentException('Missing verified date');}
 ksort($results,SORT_STRING);$hash=hash('sha256',json_encode([$delay,$results],JSON_THROW_ON_ERROR));
 return v2_atomic($d,function()use($d,$run,$slot,$token,$results,$delay,$hash){
  release_backfill_paused($d);$q=$d->prepare('SELECT i.*,g.package FROM release_backfill_items i JOIN games g ON g.id=i.game_id WHERE i.run_id=? AND i.lease_token=? ORDER BY g.package FOR UPDATE');$q->execute([$run,$token]);$rows=$q->fetchAll();
  if(!$rows)return ['state'=>'superseded'];
  $packages=array_column($rows,'package');sort($packages,SORT_STRING);if($packages!==array_keys($results))return ['state'=>'superseded'];
  $replay=true;foreach($rows as $row){if((int)$row['worker_slot']!==$slot)throw new InvalidArgumentException('Wrong release slot');if($row['result_hash']!==$hash)$replay=false;}
  if($replay)return ['state'=>'committed','replayed'=>true];
  foreach($rows as $row){if($row['result_hash']!==null)throw new DomainException('Conflicting release replay');if($row['state']!=='leased'||(int)$row['lease_until']<time())return ['state'=>'superseded'];}
  $changed=0;$counts=['found'=>0,'missing'=>0,'retry'=>0];
  foreach($rows as $row){$check=$results[$row['package']];$id=(int)$row['game_id'];$state=$check['state'];
   if($state==='found')$changed+=(int)release_backfill_write_date($d,$id,$check);
   $d->prepare('UPDATE release_backfill_items SET state=?,reason=?,next_at=?,checked_at=?,result_hash=? WHERE run_id=? AND game_id=?')->execute([$state,$check['reason'],$state==='retry'?time()+$delay:0,$check['checked_at'],$hash,$run,$id]);$counts[$state]++;
  }
  if($changed){require_once __DIR__.'/generation.php';v2_advance_catalog_generation(true,true);}
  return ['state'=>'committed','changed'=>$changed,'counts'=>$counts];
 });
}
