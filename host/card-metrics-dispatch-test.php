<?php
declare(strict_types=1);
$dir=sys_get_temp_dir().'/syzoz-card-read-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
 copy(__DIR__.'/catalog-dispatch.php',$dir.'/catalog-dispatch.php');
 file_put_contents($dir.'/read-dispatch.php',<<<'STUB'
<?php
function v2_read_dispatch(string $route,array $get,array $post,array $viewer,string $csrf):array {
 return ['items'=>[['package'=>'com.test.game','rating'=>null,'rating_count'=>0,'release_ts'=>null,'catalog_date'=>1]],'refresh'=>[]];
}
STUB);
 foreach(['detail-read.php','detail-refresh.php'] as $f)file_put_contents($dir.'/'.$f,'<?php throw new LogicException("Card metrics must not load full details or providers");');
 require $dir.'/catalog-dispatch.php';
 $result=v2_catalog_dispatch('card-metrics',['packages'=>'com.test.game'],[],[],'');
 if($result['refresh']!==[]||$result['items'][0]['rating']!==null||$result['items'][0]['rating_count']!==0)throw new LogicException('Saved null/zero or refresh contract changed');
 $legacy=v2_catalog_dispatch('card-metrics',['packages'=>'com.test.game','refresh'=>'1'],[],[],'');if($legacy['refresh_supported']!==false||$legacy['refresh']!==[])throw new LogicException('Legacy card refresh must remain a saved-data read');
 echo json_encode(['ok'=>true,'card_metrics_database_only'=>true,'no_detail_fanout'=>true,'missing_and_zero_preserved'=>true]),PHP_EOL;
}finally{foreach(glob($dir.'/*') as $f)unlink($f);rmdir($dir);}
