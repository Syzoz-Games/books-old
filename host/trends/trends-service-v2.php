<?php
declare(strict_types=1);
require_once __DIR__.'/trends-jobs.php';

function v2_trends_handle(array $viewer,bool $post):array {
    $action=$_GET['action']??'status';
    $root=__DIR__.'/trends-plans';if(!is_dir($root)&&!mkdir($root,0700,true)&&!is_dir($root))throw new RuntimeException('Unable to save analysis');
    if($action==='start'&&$post){
        $raw=file_get_contents('php://input',false,null,0,32769);if(strlen($raw)>32768)throw new InvalidArgumentException('Board is too large');
        $plan=json_decode($raw,true,64,JSON_THROW_ON_ERROR);if(!is_array($plan))throw new InvalidArgumentException('Invalid board');
        $budget=guard_consume(access_db(),'trend-start:'.$viewer['id'],12,60,time());if(!$budget['allowed']){http_response_code(429);return ['error'=>'Please wait before starting another analysis.'];}
        v2_trends_compile($plan,time());
        $id=substr(hash('sha256','database-trends-v1|'.$viewer['id'].'|'.json_encode($plan,JSON_THROW_ON_ERROR)),0,32);
        $fresh=($_GET['fresh']??'')==='1';if($fresh)$id=bin2hex(random_bytes(16));
        $path=$root.'/'.$id.'.json';
        if(!is_file($path)){
            $temp=tempnam($root,'plan-');if($temp===false)throw new RuntimeException('Unable to save analysis');
            try{chmod($temp,0600);if(file_put_contents($temp,json_encode(['viewer'=>(string)$viewer['id'],'plan'=>$plan,'fresh'=>$fresh],JSON_THROW_ON_ERROR))===false||!rename($temp,$path))throw new RuntimeException('Unable to save analysis');}finally{if(is_file($temp))unlink($temp);}
        }
        return v2_trends_job_status($id,$plan,true);
    }
    $id=$_GET['id']??'';if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Start an analysis first');
    $path=$root.'/'.$id.'.json';if(!is_file($path))throw new InvalidArgumentException('Start an analysis first');
    $saved=json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);
    if(($saved['viewer']??null)!==(string)$viewer['id'])throw new InvalidArgumentException('Start an analysis first');
    if($action==='status'&&!$post)return v2_trends_job_status($id,$saved['plan']);
    if($action!=='results'||$post){http_response_code(405);return ['error'=>'Unsupported request'];}
    $status=v2_trends_job_status($id,$saved['plan']);if($status['state']!=='ready'){http_response_code(409);return ['error'=>'Analysis is not ready','status'=>$status];}
    $options=[];foreach(['q','category','group','sort','release'] as $key)if(isset($_GET[$key]))$options[$key]=$_GET[$key];
    $offset=filter_var($_GET['offset']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>10000000]]);if($offset===false)throw new InvalidArgumentException('Invalid offset');$options['offset']=$offset;
    $options=v2_trends_options($options);$lock=null;
    for($i=0;$i<2;$i++){ $name='catalog_v2_trends_query_'.$i;if((int)v2_query('SELECT GET_LOCK(?,0)',[$name])->fetchColumn()===1){$lock=$name;break;} }
    if($lock===null){http_response_code(429);header('Retry-After: 1');return ['error'=>'Analysis is busy. Retrying shortly.'];}
    $d=catalog_v2_db();$previous=$d->query('SELECT @@session.max_statement_time')->fetchColumn();
    try{
        $d->exec('SET SESSION max_statement_time=25');$result=v2_trends_cached_page($saved['plan'],$options,(int)$status['flow_id']);if($result===null){http_response_code(409);return ['error'=>'Saved results are no longer available. Refresh the analysis.','status'=>v2_trends_job_status($id,$saved['plan'])];}
        if(isset($result['items'])&&$options['group']!==''&&($_GET['cards']??'')==='1')foreach($result['items'] as &$card)$card['platform']=$card['platform']==='steam'?'windows':'mobile';unset($card);
        return $result;
    }finally{$d->exec('SET SESSION max_statement_time='.(float)$previous);v2_query('SELECT RELEASE_LOCK(?)',[$lock]);}
}
