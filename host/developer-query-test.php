<?php
require '/home/syzondmr/catalog-migration/developer.php';
$old=file_get_contents('/home/syzondmr/catalog-migration/developer.php');$new=file_get_contents(__DIR__.'/developer.php');
$new=preg_replace('/require_once __DIR__\.\x27\/browse.php\x27;/','',$new);$new=preg_replace('/require_once __DIR__\.\x27\/transactions.php\x27;/','',$new);
$new=str_replace(['v2_developer_games_snapshot','v2_developer_games('],['test_developer_games_snapshot','test_developer_games('],$new);eval(substr($new,5));
$d=catalog_v2_db();$d->exec('SET SESSION max_statement_time=4');
foreach(['com.king.candycrushsaga','steam:570'] as $p)foreach(['','game','a','zznonexistent'] as $query)foreach(['newest','title','installs'] as $sort){$r=['package'=>$p,'q'=>$query,'order'=>$sort];$t=microtime(true);$a=v2_developer_games($r);$oldms=round(1000*(microtime(true)-$t),2);$t=microtime(true);$b=test_developer_games($r);$ms=round(1000*(microtime(true)-$t),2);if($a!==$b)throw new LogicException('Parity mismatch');echo json_encode(['package'=>$p,'query'=>$query,'sort'=>$sort,'old_ms'=>$oldms,'new_ms'=>$ms,'total'=>$b['total'],'ok'=>true]),"\n";}
