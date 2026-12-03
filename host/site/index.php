<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/apkpure-explorer/access.php';
$viewer=access_current();if(!$viewer){header('Location: login.php');exit;}
$pageCsrf=access_csrf();session_write_close();header('Cache-Control: private, no-store');header('Vary: Cookie');
$html=file_get_contents(__DIR__.'/index.html');$html=str_replace('<meta name="catalog-csrf" content="">','<meta name="catalog-csrf" content="'.htmlspecialchars($pageCsrf,ENT_QUOTES,'UTF-8').'">',$html);
$html=str_replace('<body class="explorer-page">','<body class="explorer-page" data-role="'.($viewer['role']==='admin'?'admin':'user').'" data-viewer-id="'.(int)$viewer['id'].'">',$html);
// Serve the first page with the document when possible; busy/unready indexes retain the API fallback.
try {
    require_once dirname(__DIR__,2).'/catalog-migration/catalog-dispatch.php';
    require_once dirname(__DIR__,2).'/steam-explorer/catalog-bootstrap.php';
    $params=catalog_initial_params($_GET,$_COOKIE);
    if($params!==null){
        $start=microtime(true);$initial=['params'=>$params,'data'=>v2_catalog_dispatch('bootstrap',$params,[],$viewer,$pageCsrf)];
        $json=json_encode($initial,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
        $html=str_replace('</head>','<script id="catalog-initial-data" type="application/json">'.$json.'</script></head>',$html);
        header('Server-Timing: initial_catalog;dur='.round((microtime(true)-$start)*1000,2));
    }
}catch(Throwable $e){error_log('Initial catalog: '.$e->getMessage());}
echo $html;
