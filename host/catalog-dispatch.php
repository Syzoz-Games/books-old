<?php
declare(strict_types=1);require_once __DIR__.'/read-dispatch.php';
/** Provider I/O happens before the read snapshot; normal catalog reads stay database-only. */
function v2_catalog_dispatch(string $route,array $get,array $post,array $viewer,string $csrf):array {
 $refresh=$get['refresh']??'';if(!is_string($refresh)||!in_array($refresh,['','0','1'],true))throw new InvalidArgumentException('Invalid refresh option');unset($get['refresh']);$extra=[];
 if($refresh==='1'&&!in_array($route,['detail','versions','card-metrics'],true))throw new InvalidArgumentException('This route cannot refresh provider data');
 if(($refresh==='1'&&in_array($route,['detail','versions'],true))||$route==='versions'){
  require_once __DIR__.'/detail-refresh.php';$package=$get['package']??null;if(!is_string($package))throw new InvalidArgumentException('Invalid package');$extra=v2_refresh_mobile_details($package,$route==='versions');
 }
 if($route==='ratings'){require_once __DIR__.'/market-refresh.php';$package=$get['package']??null;if(!is_string($package))throw new InvalidArgumentException('Invalid package');$extra=v2_refresh_market_ratings($package);}
 $out=v2_read_dispatch($route,$get,$post,$viewer,$csrf);
 // Cached clients may still request card refresh; serve saved values without provider I/O.
 if($route==='card-metrics')$out['refresh_supported']=false;
 if($refresh==='1'||$route==='versions'||$route==='ratings'){if(!isset($extra['_refresh_after']))unset($out['_refresh_parts']);$out=array_merge($out,$extra);}
 return $out;
}
