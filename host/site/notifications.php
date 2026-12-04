<?php
declare(strict_types=1);
ini_set('display_errors','0');header('Content-Type: application/json');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
require dirname(__DIR__,2).'/apkpure-explorer/access.php';
$user=access_require();$method=$_SERVER['REQUEST_METHOD'];
if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit('{"error":"Method not allowed."}');}
if($method==='POST')access_check_csrf();session_write_close();
try {
    require dirname(__DIR__,2).'/apkpure-explorer/store-notifications.php';
    $db=new PDO('sqlite:'.access_directory().'/store-notifications.sqlite3');$db->exec('PRAGMA journal_mode=WAL');
    $service=new StoreNotifications($db,'notifications_store_games');$id=(int)$user['id'];$now=time();
    if($method==='POST'){
        if((int)($_SERVER['CONTENT_LENGTH']??0)>4096)throw new InvalidArgumentException('Request too large.');
        $raw=file_get_contents('php://input',false,null,0,4097);if(strlen($raw)>4096)throw new InvalidArgumentException('Request too large.');
        $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);if(!is_array($input))throw new InvalidArgumentException('Invalid request.');
        $action=$input['action']??'';
        if($action==='follow'){
            if(!is_string($input['package']??null))throw new InvalidArgumentException('Invalid game.');
            $service->follow($id,notifications_resolve($input['package']),$now);
        }elseif(in_array($action,['unfollow','read','read_all','dismiss','clear_read'],true)){
            if(!is_int($input['id']??null)||$input['id']<1)throw new InvalidArgumentException('Invalid notification.');
            if($action==='unfollow')$service->unfollow($id,$input['id']);
            elseif($action==='read_all')$service->markAll($id,$input['id'],$now);
            elseif($action==='dismiss')$service->dismiss($id,$input['id'],$now);
            elseif($action==='clear_read')$service->clearRead($id,$input['id'],$now);
            else {if(!is_bool($input['read']??null))throw new InvalidArgumentException('Invalid read state.');$service->mark($id,$input['id'],$input['read'],$now);}
        }else throw new InvalidArgumentException('Unknown action.');
    }
    $before=$_GET['before']??'0';$filter=$_GET['filter']??'all';
    if(!is_string($before)||!preg_match('/^[0-9]{1,18}$/D',$before)||!in_array($filter,['all','unread'],true))throw new InvalidArgumentException('Invalid feed filter.');
    $service->refresh($id,$now);
    echo json_encode($service->feed($id,$filter==='unread',(int)$before),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(InvalidArgumentException|JsonException $e){http_response_code(400);echo json_encode(['error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('Store notifications: '.$e->getMessage());http_response_code(503);echo '{"error":"Notifications are temporarily unavailable. Please retry."}';}
