<?php
declare(strict_types=1);

/** Public-to-admin projection only: never return tickets, receipts, or raw log text. */
function management_pipeline_controller_report(string $root):array {
    $path=$root.'/pipeline-controller-last.log';
    if(!is_file($path))return ['state'=>'waiting','last_checked_at'=>null];
    $mtime=filemtime($path);$raw=file_get_contents($path,false,null,0,8193);
    $result=is_string($raw)&&strlen($raw)<=8192?json_decode(trim($raw),true):null;
    $states=['busy','paused','started','dispatched','running','retry_backoff','awaiting_dispatch_visibility','awaiting_run_attempt','pending','ready','done','play','steam','index','attached','awaiting_dispatch','awaiting_plan','importing','import_error'];
    $state=is_array($result)&&in_array($result['state']??null,$states,true)?$result['state']:'unavailable';
    $out=['state'=>$state,'last_checked_at'=>$mtime===false?null:$mtime];
    if(is_array($result)&&in_array($result['retry_state']??null,['retrying_failed_jobs','awaiting_retry_acknowledgement'],true))$out['retry_state']=$result['retry_state'];
    if(is_array($result)&&is_int($result['waiting_artifacts']??null)&&$result['waiting_artifacts']>=0&&$result['waiting_artifacts']<=61)$out['waiting_artifacts']=$result['waiting_artifacts'];
    if(is_array($result)&&is_array($result['newly_applied']??null)&&count($result['newly_applied'])<=61)$out['applied_this_tick']=count($result['newly_applied']);
    if(is_array($result)&&in_array($result['conclusion']??null,['success','failure','cancelled','timed_out','action_required','neutral','skipped','stale'],true))$out['run_conclusion']=$result['conclusion'];
    return $out;
}

/** Indexed, cycle-scoped aggregates. This function never starts work or reads game documents. */
function management_pipeline_status(PDO $db,?array $controller=null):array {
    $fetch=function(string $sql,array $params=[] )use($db):array{$q=$db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);};
    $control=$fetch('SELECT active_cycle,paused FROM pipeline_control WHERE id=1')[0]??null;
    if(!$control)throw new RuntimeException('Pipeline control unavailable');
    $active=$control['active_cycle']===null?null:(int)$control['active_cycle'];
    $cycles=$active===null?$fetch('SELECT id,state,created_at,completed_at FROM pipeline_cycles ORDER BY id DESC LIMIT 1'):$fetch('SELECT id,state,created_at,completed_at FROM pipeline_cycles WHERE id=?',[$active]);
    $cycle=$cycles[0]??null;
    if($active!==null&&$cycle===null)throw new RuntimeException('Active cycle unavailable');
    if($cycle){foreach(['id','created_at','completed_at'] as $key)$cycle[$key]=$cycle[$key]===null?null:(int)$cycle[$key];if(!in_array($cycle['state'],['play','steam','index','done','superseded'],true))throw new RuntimeException('Unknown cycle state');}
    $result=['schema'=>2,'checked_at'=>time(),'paused'=>(bool)$control['paused'],'active_cycle'=>$active,'cycle'=>$cycle,'stage_order'=>['google_play','steam','index'],'stages'=>[],'controller'=>$controller??['state'=>'unknown','last_checked_at'=>null]];
    foreach(['google_play','steam'] as $provider){
        $result['stages'][$provider]=['state'=>'pending','workers'=>60,'discovery'=>['pages_total'=>null,'pages_started'=>0,'pages_done'=>0,'identities_processed'=>0],'refresh'=>['batches_done'=>0,'batches_pending'=>0,'ids_scanned'=>0,'max_game_id'=>0,'scan_done'=>false],'deferred_observations'=>0,'run'=>null];
    }
    $result['stages']['steam']['rankings']=['completed'=>0,'total'=>3];
    $result['stages']['index']=['state'=>'pending','pending_items'=>null,'search_pending'=>null,'growth_pending'=>null,'captured_at'=>null,'completed_at'=>null];
    if(!$cycle)return $result;
    $id=$cycle['id'];$position=array_search($cycle['state'],['play','steam','index','done'],true);
    foreach(['google_play','steam','index'] as $i=>$provider)$result['stages'][$provider]['state']=$position>$i?'done':($position===$i?'running':'pending');
    foreach($fetch('SELECT provider,scan_done,cursor_id,max_game_id FROM pipeline_stages WHERE cycle_id=?',[$id]) as $row){
        if(!isset($result['stages'][$row['provider']]['refresh']))continue;
        $refresh=&$result['stages'][$row['provider']]['refresh'];$refresh['scan_done']=(bool)$row['scan_done'];$refresh['ids_scanned']=(int)$row['cursor_id'];$refresh['max_game_id']=(int)$row['max_game_id'];unset($refresh);
    }
    foreach($fetch('SELECT provider,page_count FROM pipeline_discovery_plans WHERE cycle_id=?',[$id]) as $row)if(isset($result['stages'][$row['provider']]['discovery']))$result['stages'][$row['provider']]['discovery']['pages_total']=(int)$row['page_count'];
    foreach($fetch('SELECT provider,COUNT(*) pages_started,COALESCE(SUM(processed=total_items),0) pages_done,COALESCE(SUM(processed),0) identities_processed FROM pipeline_discovery_pages WHERE cycle_id=? GROUP BY provider',[$id]) as $row){
        if(!isset($result['stages'][$row['provider']]['discovery']))continue;
        foreach(['pages_started','pages_done','identities_processed'] as $key)$result['stages'][$row['provider']]['discovery'][$key]=(int)$row[$key];
    }
    foreach($fetch('SELECT provider,state,COUNT(*) batches FROM pipeline_batches WHERE cycle_id=? GROUP BY provider,state',[$id]) as $row){
        if(!isset($result['stages'][$row['provider']]['refresh']))continue;
        $key=$row['state']==='done'?'batches_done':'batches_pending';$result['stages'][$row['provider']]['refresh'][$key]+=(int)$row['batches'];
    }
    foreach($fetch('SELECT provider,COUNT(*) issues FROM pipeline_observation_issues WHERE cycle_id=? GROUP BY provider',[$id]) as $row)if(isset($result['stages'][$row['provider']]['deferred_observations']))$result['stages'][$row['provider']]['deferred_observations']=(int)$row['issues'];
    foreach($fetch('SELECT provider,expected_sha,run_id,run_attempt,dispatched_at FROM pipeline_runs WHERE cycle_id=?',[$id]) as $row){
        if(!isset($result['stages'][$row['provider']]['workers']))continue;
        $run=is_string($row['run_id'])&&preg_match('/^[1-9][0-9]{0,29}$/D',$row['run_id'])?$row['run_id']:null;
        $result['stages'][$row['provider']]['run']=['id'=>$run,'attempt'=>(int)$row['run_attempt'],'url'=>$run===null?null:'https://github.com/Syzoz-Games/books-old/actions/runs/'.$run,'sha'=>$row['expected_sha'],'dispatched_at'=>(int)$row['dispatched_at']];
    }
    $result['stages']['steam']['rankings']['completed']=(int)($fetch('SELECT COUNT(*) n FROM pipeline_ranking_receipts WHERE cycle_id=?',[$id])[0]['n']??0);
    $index=$fetch('SELECT state,captured_at,completed_at FROM pipeline_index_runs WHERE cycle_id=?',[$id])[0]??null;
    if($index){
        $stage=&$result['stages']['index'];
        $stage['search_pending']=(int)($fetch('SELECT COUNT(*) n FROM pipeline_index_items WHERE cycle_id=?',[$id])[0]['n']??0);
        // Match the finite cutoff used by the worker, not newly due work.
        $stage['growth_pending']=$index['state']==='ready'?0:(int)($fetch('SELECT COUNT(*) n FROM install_history_state WHERE growth_refresh_at<=?',[(int)$index['captured_at']])[0]['n']??0);
        $stage['pending_items']=$stage['search_pending']+$stage['growth_pending'];
        foreach(['captured_at','completed_at'] as $key)$stage[$key]=$index[$key]===null?null:(int)$index[$key];
        if($index['state']==='ready')$stage['state']='done';
        unset($stage);
    }
    // A new dispatch supersedes the previous run's retry report immediately.
    $provider=match($cycle['state']){'play'=>'google_play','steam'=>'steam',default=>null};
    $run=$provider===null?null:$result['stages'][$provider]['run'];
    if($run&&is_int($result['controller']['last_checked_at']??null)&&$result['controller']['last_checked_at']<$run['dispatched_at']){
        $result['controller']=['state'=>$run['id']===null?'awaiting_dispatch_visibility':'running','last_checked_at'=>$result['controller']['last_checked_at']];
    }
    return $result;
}
