<?php
declare(strict_types=1);require __DIR__.'/search-sync.php';require __DIR__.'/growth-maintenance.php';require_once __DIR__.'/maintenance-gate.php';
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
$lock=v2_maintenance_lock();if($lock===null){echo json_encode(['state'=>'busy']),PHP_EOL;exit(0);}
$started=microtime(true);
try{
 $active=v2_maintenance_active_cycle(catalog_v2_db());
 if($active!==null){$report=['state'=>'deferred','reason'=>'pipeline_active','cycle'=>$active,'checked_at'=>time()];}
 else{
 $search=v2_search_sync(10);$growth=0;$deadline=microtime(true)+10;do{$n=v2_growth_maintain(200);$growth+=$n;}while($n>0&&microtime(true)<$deadline);
 $pending=(int)catalog_v2_db()->query('SELECT COUNT(*) FROM install_history_state WHERE growth_refresh_at<=UNIX_TIMESTAMP()')->fetchColumn();
 $report=['state'=>$search['state']==='ready'&&$pending===0?'ready':'pending','checked_at'=>time(),'search'=>$search,'growth'=>['refreshed'=>$growth,'pending'=>$pending],'seconds'=>round(microtime(true)-$started,3)];
 }
 $temp=__DIR__.'/catalog-maintenance-report.json.tmp';file_put_contents($temp,json_encode($report,JSON_THROW_ON_ERROR));chmod($temp,0600);rename($temp,__DIR__.'/catalog-maintenance-report.json');echo json_encode($report,JSON_THROW_ON_ERROR),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage().PHP_EOL);exit(1);}finally{v2_maintenance_unlock($lock);}
