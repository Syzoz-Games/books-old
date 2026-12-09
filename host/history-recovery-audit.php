<?php
declare(strict_types=1);
// Read-only scan. Emits only package/count/timestamp evidence, never queue credentials.
require_once __DIR__.'/bootstrap.php';
if(PHP_SAPI!=='cli')throw new LogicException('CLI only');
$path=$argv[1]??throw new InvalidArgumentException('Output JSONL required');
$out=fopen($path,'x');if(!$out)throw new RuntimeException('Output already exists');chmod($path,0600);
$d=catalog_v2_db();$counts=['metric_candidates'=>0,'queue_candidates'=>0,'queue_payloads'=>0];$now=time();
$emit=function(array $row)use($out,$now){if(!is_string($row['package'])||!preg_match('/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/D',$row['package'])||$row['observed_at']<1||$row['observed_at']>$now+300||$row['total_installs']<0||$row['total_installs']>9007199254740991)throw new RuntimeException('Invalid saved evidence');fwrite($out,json_encode($row,JSON_THROW_ON_ERROR)."\n");};
$last=0;
do{$q=$d->prepare("SELECT g.id,g.package,m.installs,m.installs_checked_at,s.total_installs existing FROM games g JOIN game_metrics m ON m.game_id=g.id LEFT JOIN install_samples s ON s.game_id=g.id AND s.observed_at=m.installs_checked_at WHERE g.id>? AND g.platform='mobile' AND m.installs_source='google_play' AND m.installs_estimated=0 AND m.installs IS NOT NULL AND m.installs_checked_at>0 AND (s.game_id IS NULL OR s.total_installs<>m.installs) ORDER BY g.id LIMIT 2000");$q->execute([$last]);$rows=$q->fetchAll();
 foreach($rows as $r){$last=(int)$r['id'];$existing=$r['existing'];
  $emit(['package'=>$r['package'],'observed_at'=>(int)$r['installs_checked_at'],'total_installs'=>(int)$r['installs'],'source'=>'game_metrics','game_id'=>$last,'conflict'=>$existing!==null]);$counts['metric_candidates']++;
 }
}while(count($rows)===2000);
$last=0;
do{$q=$d->prepare("SELECT id,cycle_id,payload FROM pipeline_checkpoint_queue WHERE id>? AND provider='google_play' AND LENGTH(payload)>0 ORDER BY id LIMIT 100");$q->execute([$last]);$rows=$q->fetchAll();
 foreach($rows as $r){$last=(int)$r['id'];$p=json_decode($r['payload'],true,512,JSON_THROW_ON_ERROR);$counts['queue_payloads']++;
  foreach(($p['records']??[]) as $package=>$record){$play=$record['play']??[];if(!is_int($play['install_count']??null)||!is_int($play['checked_at']??null)||($play['package']??null)!==$package)continue;
   $emit(['package'=>$package,'observed_at'=>$play['checked_at'],'total_installs'=>$play['install_count'],'source'=>'checkpoint_queue','cycle'=>(int)$r['cycle_id'],'queue_id'=>$last]);$counts['queue_candidates']++;
  }
 }
}while(count($rows)===100);
fclose($out);echo json_encode($counts+['output'=>$path,'sha256'=>hash_file('sha256',$path)]),"\n";
