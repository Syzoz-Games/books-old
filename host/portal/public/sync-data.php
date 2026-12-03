<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
require_once dirname(__DIR__).'/app/admin-session.php';
try {
    $config=\SyzozManagementAuth\configuration();
    \SyzozManagementAuth\transport($config);\SyzozManagementAuth\start($config);
    $admin=\SyzozManagementAuth\requireAdmin($config);$csrf=$_SESSION['csrf'];$input=null;
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if($method==='GET'){
        if(($_GET['action']??'status')!=='status')throw new InvalidArgumentException('Use POST for pipeline controls.');
    }elseif($method==='POST'){
        \SyzozManagementAuth\csrf();
        if(!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json'))throw new \SyzozManagementAuth\SessionError('JSON is required.',415);
        if((int)($_SERVER['CONTENT_LENGTH']??0)>8192)throw new InvalidArgumentException('Request too large.');
        $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new InvalidArgumentException('Request too large.');
        $input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);if(!is_array($input)||array_is_list($input))throw new InvalidArgumentException('Provide a JSON object.');
    }else throw new \SyzozManagementAuth\SessionError('GET or POST required.',405);
    session_write_close();
    $home=$config['sync_source_directory']??(($config['demo']??false)?null:dirname(__DIR__,2));
    if(!$home)throw new \SyzozManagementAuth\SessionError('Sync activity is available on the production workspace.',503);
    require_once $home.'/catalog-migration/bootstrap.php';
    require_once dirname(__DIR__).'/app/pipeline-status.php';
    $db=catalog_v2_db();$db->exec('SET SESSION max_statement_time=3');
    if($input!==null){
        if(isset($config['catalog_access_directory']))define('SYZOZ_CATALOG_ACCESS_DIR',$config['catalog_access_directory']);
        require_once dirname(__DIR__).'/app/catalog-store.php';
        require_once $home.'/apkpure-explorer/request-guard.php';
        guard_request(['id'=>'management:'.$admin['id'],'role'=>'admin'],'sync-control');
        require_once $home.'/catalog-migration/pipeline-control-state.php';
        require_once dirname(__DIR__).'/app/pipeline-control.php';
        $action=management_pipeline_action($db,$input);
        \SyzozManagementAuth\auditSync($config,$admin,(string)$input['action']);
    }
    $out=management_pipeline_status($db,management_pipeline_controller_report($home.'/catalog-migration'));
    if(isset($action))$out['action_result']=$action;
    $out['csrf']=$csrf;echo json_encode($out,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
}catch(\SyzozManagementAuth\SessionError $e){http_response_code($e->status);echo json_encode(['error'=>$e->getMessage()]);}
catch(InvalidArgumentException|JsonException $e){http_response_code(400);echo json_encode(['error'=>$e instanceof JsonException?'Invalid JSON request.':$e->getMessage()]);}
catch(DomainException $e){http_response_code(409);echo json_encode(['error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('Management pipeline status: '.get_class($e));http_response_code(503);echo '{"error":"Pipeline status is unavailable. Retry shortly."}';}
