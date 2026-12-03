<?php
declare(strict_types=1);require __DIR__.'/update-envelope.php';
function fallback_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();$d->beginTransaction();
try{
 $now=time();$p='com.syzoz.test.date'.bin2hex(random_bytes(5));$update=$now-86400;
 $row=['metadata'=>['package_name'=>$p,'title'=>'Date fallback fixture','update_date'=>gmdate('c',$update)],'categories'=>['GAME_PUZZLE'],'commerce'=>[],'play'=>['package'=>$p,'checked_at'=>$now-30,'release_fallback_ts'=>$update]];
 $send=function($r)use($p){return v2_apply_update_envelope(['schema'=>1,'kind'=>'google_play','details_mode'=>'worker_patch','records'=>[$p=>$r]]);};
 $get=function()use($d,$p){$q=$d->prepare('SELECT release_ts,release_basis,store_release_ts FROM games WHERE package=?');$q->execute([$p]);return $q->fetch();};
 $send($row);$r=$get();fallback_check((int)$r['release_ts']===$update&&$r['release_basis']==='update'&&$r['store_release_ts']===null,'Missing release did not use flagged update date');
 $charted=$row;$charted['play']['checked_at']=$now-25;$charted['play']['install_count']=0;$send($charted);$r=$get();fallback_check((int)$r['release_ts']===$now-25&&$r['release_basis']==='recorded','First saved zero-install chart observation did not supersede update');
 $actual=$row;unset($actual['play']['release_fallback_ts']);$actual['play']['release_ts']=1577836800;$actual['play']['checked_at']=$now-20;$send($actual);$r=$get();fallback_check((int)$r['release_ts']===1577836800&&$r['release_basis']==='store','Real release did not supersede update fallback');
 $later=$row;$later['play']['checked_at']=$now-10;$later['metadata']['update_date']=gmdate('c',$now-1);$later['play']['release_fallback_ts']=$now-1;$send($later);$r=$get();fallback_check((int)$r['release_ts']===1577836800&&$r['release_basis']==='store','Fallback overwrote confirmed release');
 $bad=$later;$bad['play']['release_fallback_ts']=$update;$rejected=false;try{$send($bad);}catch(InvalidArgumentException $e){$rejected=true;}fallback_check($rejected,'Inconsistent update fallback accepted');
 echo json_encode(['ok'=>true,'update_fallback'=>true,'provenance_retained'=>true,'real_release_supersedes'=>true,'confirmed_release_preserved'=>true,'mismatch_rejected'=>true,'rolled_back'=>true]),PHP_EOL;
}finally{$d->rollBack();}
