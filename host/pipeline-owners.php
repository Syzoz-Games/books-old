<?php
declare(strict_types=1);require_once __DIR__.'/pipeline-discovery.php';
/** Single bulk lane. Source-wide rate reservation survives job retries and new cycles. */
function pipeline_owner_state(int $cycle):array {
 pipeline_require_active($cycle,'steam');$d=catalog_v2_db();
 return v2_atomic($d,function()use($d,$cycle){
  $d->query('SELECT id FROM pipeline_control WHERE id=1 FOR UPDATE')->fetchColumn();
  $q=$d->prepare('SELECT * FROM pipeline_owner_runs WHERE cycle_id=?');$q->execute([$cycle]);if($r=$q->fetch())return $r;
  $q=$d->prepare("SELECT cycle_id,completed_at,first_observed_at FROM pipeline_owner_runs WHERE state='done' AND source_cycle IS NULL AND invalid_rows=0 AND first_observed_at>? ORDER BY first_observed_at DESC LIMIT 1");$q->execute([time()-86400]);$cached=$q->fetch();
  $d->prepare('INSERT INTO pipeline_owner_runs(cycle_id,state,source_cycle,completed_at,first_observed_at) VALUES(?,?,?,?,?)')->execute([$cycle,$cached?'done':'pending',$cached?$cached['cycle_id']:null,$cached?$cached['completed_at']:null,$cached?$cached['first_observed_at']:null]);
  $q=$d->prepare('SELECT * FROM pipeline_owner_runs WHERE cycle_id=?');$q->execute([$cycle]);return $q->fetch();
 });
}
function pipeline_owner_reserve(int $cycle,int $page):array {
 $r=pipeline_owner_state($cycle);if($r['state']==='done')return ['state'=>'done'];if((int)$r['next_page']!==$page)throw new InvalidArgumentException('Unexpected owner page');
 $d=catalog_v2_db();return v2_atomic($d,function()use($d,$cycle){$r=$d->query("SELECT next_request_at FROM pipeline_source_limits WHERE source='steamspy_all' FOR UPDATE")->fetchColumn();$now=time();if((int)$r>$now)return ['state'=>'wait','seconds'=>(int)$r-$now];$d->prepare("UPDATE pipeline_source_limits SET next_request_at=? WHERE source='steamspy_all'")->execute([$now+60]);$d->prepare('UPDATE pipeline_owner_runs SET reserved_at=? WHERE cycle_id=?')->execute([$now,$cycle]);return ['state'=>'reserved','checked_at'=>$now];});
}
function pipeline_owner_submit(int $cycle,array $payload):array {
 $page=$payload['page']??null;$at=$payload['checked_at']??null;$rows=$payload['records']??null;$invalid=$payload['invalid_appids']??null;$total=$payload['source_rows']??null;
 if(!is_int($page)||$page<0||$page>10000||!is_int($at)||$at<1063324800||$at>time()+300||!is_array($rows)||!array_is_list($rows)||!is_array($invalid)||!array_is_list($invalid)||!is_int($total)||$total<0||$total>1000||count($rows)+count($invalid)!==$total||($page===0&&$total===0)||($total>0&&!$rows))throw new InvalidArgumentException('Invalid owner page');
 $seen=[];foreach($rows as $r){$id=$r['appid']??null;if(!is_int($id)||$id<1||$id>4294967295||isset($seen[$id])||($r['installs_checked_at']??null)!==$at||array_diff(array_keys($r),['appid','installs','installs_max','installs_estimated','installs_source','installs_checked_at']))throw new InvalidArgumentException('Invalid ownership record');$seen[$id]=true;}
 foreach($invalid as $id){if(!is_int($id)||$id<1||$id>4294967295||isset($seen[$id]))throw new InvalidArgumentException('Invalid missing owner observation');$seen[$id]=true;}
 $identities=array_keys($seen);sort($identities,SORT_NUMERIC);$identityHash=hash('sha256',json_encode($identities,JSON_THROW_ON_ERROR));
 $hash=hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR));$d=catalog_v2_db();return v2_atomic($d,function()use($d,$cycle,$page,$at,$rows,$invalid,$total,$hash,$identityHash){
  pipeline_require_active($cycle,'steam');$q=$d->prepare('SELECT * FROM pipeline_owner_runs WHERE cycle_id=? FOR UPDATE');$q->execute([$cycle]);$saved=$q->fetch();if(!$saved)throw new InvalidArgumentException('Owner lane not initialized');
  if($saved['last_page']!==null&&(int)$saved['last_page']===$page){if(!hash_equals($saved['last_hash'],$hash))throw new InvalidArgumentException('Conflicting owner page replay');return json_decode($saved['last_receipt'],true,512,JSON_THROW_ON_ERROR);}
  if($saved['state']!=='pending'||(int)$saved['next_page']!==$page)throw new InvalidArgumentException('Unexpected owner page');
  if($saved['reserved_at']===null||(int)$saved['reserved_at']!==$at)throw new InvalidArgumentException('Owner page does not match source reservation');
  if($total>0&&$saved['last_identity_hash']!==null&&hash_equals($saved['last_identity_hash'],$identityHash))throw new InvalidArgumentException('Source repeated the previous ownership page');
  $known=[];if($rows){$packages=array_map(fn($r)=>'steam:'.$r['appid'],$rows);$q=$d->prepare("SELECT package FROM games WHERE platform='windows' AND package IN (".implode(',',array_fill(0,count($packages),'?')).')');$q->execute($packages);$known=array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);}
  $apply=[];foreach($rows as $r){if(isset($known['steam:'.$r['appid']]))$apply[]=$r;}
  // SteamSpy pages contain up to 1,000 entries; the shared history contract
  // accepts 500. Keep every chunk and the page receipt in this outer transaction.
  $result=[];foreach(array_chunk($apply,500) as $chunk){
   $samples=array_map(static fn($r)=>['package'=>'steam:'.$r['appid'],'revision'=>$at,'points'=>[['observed_at'=>$at,'total_installs'=>$r['installs'],'period'=>1]]],$chunk);
   $result[]=v2_apply_update_envelope(['schema'=>1,'kind'=>'steam_metrics','records'=>$chunk,'history'=>['schema'=>1,'mode'=>'merge','games'=>$samples]]);
  }
  $done=$total===0;$receipt=['state'=>$done?'done':'pending','next_page'=>$page+1,'source_rows'=>$total,'known_rows'=>count($apply),'unknown_rows'=>count($rows)-count($apply),'invalid_rows'=>count($invalid),'result'=>$result];
  $d->prepare('UPDATE pipeline_owner_runs SET next_page=?,state=?,completed_at=?,first_observed_at=COALESCE(first_observed_at,?),reserved_at=NULL,last_identity_hash=?,observed_rows=observed_rows+?,updated_rows=updated_rows+?,unknown_rows=unknown_rows+?,invalid_rows=invalid_rows+?,last_page=?,last_hash=?,last_receipt=? WHERE cycle_id=?')->execute([$page+1,$receipt['state'],$done?time():null,$at,$identityHash,$total,count($apply),$receipt['unknown_rows'],count($invalid),$page,$hash,json_encode($receipt,JSON_THROW_ON_ERROR),$cycle]);return $receipt;
 });
}
