<?php
declare(strict_types=1);
header('Content-Type: application/json');header('Cache-Control: private, max-age=300');ini_set('display_errors','0');
$home=dirname(__DIR__,2);
require $home.'/apkpure-explorer/access.php';$viewer=access_require();session_write_close();
require $home.'/apkpure-explorer/request-guard.php';guard_request($viewer,'categories');
try{
 require_once $home.'/catalog-migration/browse.php';
 echo json_encode(['categories'=>v2_categories('all'),'engines'=>v2_engines('windows'),'countries'=>v2_country_options()],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){http_response_code(503);error_log('Studio options: '.$e->getMessage());echo '{"error":"Filter choices unavailable. Try opening the editor again."}';}
