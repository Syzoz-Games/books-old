<?php
declare(strict_types=1);
// Read-only integration parity against installed canonical readers. No production writes.
require '/home/syzondmr/catalog-migration/browse.php';
function candidate_code(string $file,array $renames):void{$s=file_get_contents(__DIR__.'/'.$file);$s=preg_replace('/require_once __DIR__\.\x27[^\x27]+\x27;/','',$s);$s=str_replace(array_keys($renames),array_values($renames),$s);eval(substr($s,5));}
candidate_code('title-page.php',['v2_title_page('=>'candidate_title_page(']);
candidate_code('browse.php',['v2_query('=>'candidate_query(','v2_games_query('=>'candidate_games_query(','v2_games('=>'candidate_games(','v2_title_page('=>'candidate_title_page(']);
$d=catalog_v2_db();$d->exec('SET SESSION max_statement_time=15');
$cases=[
 ['platform'=>'mobile','order'=>'title','availability'=>'removed'],
 ['platform'=>'mobile','order'=>'title_desc','availability'=>'live','page'=>2],
 ['platform'=>'windows','order'=>'title','availability'=>'removed'],
 ['platform'=>'mobile','order'=>'rating_count_desc','availability'=>'removed'],
 ['platform'=>'mobile','order'=>'installs_desc','availability'=>'live','page'=>2],
 ['platform'=>'mobile','order'=>'title'],
];foreach(isset($argv[1])?[json_decode($argv[1],true,512,JSON_THROW_ON_ERROR)]:$cases as $r){$t=microtime(true);$actual=candidate_games($r);$candidateMs=round(1000*(microtime(true)-$t),2);$t=microtime(true);$reference=v2_games($r);$oldMs=round(1000*(microtime(true)-$t),2);if($actual!==$reference)throw new LogicException('Browse parity mismatch '.json_encode($r));if(count(array_unique(array_column($actual['games'],'package')))!==count($actual['games']))throw new LogicException('Duplicate page results');echo json_encode(['request'=>$r,'old_ms'=>$oldMs,'candidate_ms'=>$candidateMs,'rows'=>count($actual['games']),'total'=>$actual['total'],'ok'=>true]),"\n";}
