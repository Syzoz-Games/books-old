<?php
declare(strict_types=1);
require_once __DIR__.'/history-append.php';
if(PHP_SAPI!=='cli')throw new LogicException('CLI only');
$input=$argv[1]??'';$output=$argv[2]??'';
if(!$input||!$output)throw new InvalidArgumentException('Evidence and plan paths required');
$days=[];$f=fopen($input,'r');while(($line=fgets($f))!==false){$r=json_decode($line,true,512,JSON_THROW_ON_ERROR);if(!in_array($r['source']??'', ['game_metrics','checkpoint_queue'],true))throw new RuntimeException('Unknown evidence');$key=$r['package'].':'.intdiv($r['observed_at'],86400);if(!isset($days[$key])||$r['observed_at']>$days[$key]['observed_at'])$days[$key]=$r;elseif($r['observed_at']===$days[$key]['observed_at']&&$r['total_installs']!==$days[$key]['total_installs'])throw new RuntimeException('Conflicting evidence');}fclose($f);
$out=fopen($output,'x');if(!$out)throw new RuntimeException('Plan already exists');chmod($output,0600);$d=catalog_v2_db();$counts=['evidence_days'=>count($days),'missing_days'=>0,'newer_readings'=>0,'already_represented'=>0,'unknown_packages'=>0,'conflicts'=>0];
$game=$d->prepare("SELECT id FROM games WHERE package=? AND platform='mobile'");$day=$d->prepare('SELECT observed_at,total_installs FROM install_samples WHERE game_id=? AND observed_at>=? AND observed_at<? ORDER BY observed_at DESC LIMIT 1');
foreach($days as $r){$game->execute([$r['package']]);$id=$game->fetchColumn();if($id===false){$counts['unknown_packages']++;continue;}$start=intdiv($r['observed_at'],86400)*86400;$day->execute([$id,$start,$start+86400]);$old=$day->fetch();
 if($old&&(int)$old['observed_at']>=$r['observed_at']){if((int)$old['observed_at']===$r['observed_at']&&(int)$old['total_installs']!==$r['total_installs'])$counts['conflicts']++;else $counts['already_represented']++;continue;}
 $reason=$old?'newer_readings':'missing_days';$counts[$reason]++;$r['reason']=$reason;fwrite($out,json_encode($r,JSON_THROW_ON_ERROR)."\n");
}fclose($out);echo json_encode($counts+['evidence_sha256'=>hash_file('sha256',$input),'plan_sha256'=>hash_file('sha256',$output),'plan'=>$output]),"\n";
