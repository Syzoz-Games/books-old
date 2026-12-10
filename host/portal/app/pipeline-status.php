<?php
declare(strict_types=1);

/** Public-to-admin projection only: never return tickets, receipts, or raw log text. */
function management_pipeline_controller_report(string $root):array {
    $path=$root.'/pipeline-controller-last.log';
    if(!is_file($path))return ['state'=>'waiting','last_checked_at'=>null];
    $mtime=filemtime($path);$raw=file_get_contents($path,false,null,0,8193);
    // Cron opens the log before a bounded pass finishes; empty is not a failure.
    if(is_string($raw)&&trim($raw)==='')return ['state'=>'checking','last_checked_at'=>$mtime===false?null:$mtime];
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

/** At most 122 operational rows, using the (cycle_id,provider,slot) primary key.
 * A reserved refresh batch is not a running collector or a received upload.
 */
function management_pipeline_missing_optional_table(PDO $db,PDOException $error,string $table):bool {
    if(($error->errorInfo[0]??null)==='42S02'||($error->errorInfo[1]??null)===1146)return true;
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'&&str_contains($error->getMessage(),'no such table: '.$table);
}
function management_pipeline_artifact_delivery(PDO $db,int $cycle):array {
    try{
        // Read the scan marker and its receipts in one statement: a concurrent
        // scan commit must not pair a new marker with the previous receipt set.
        $q=$db->prepare('SELECT s.provider,s.slot,s.state,s.artifact_id,s.updated_at,o.checked_at AS observed_at FROM pipeline_artifact_slots s LEFT JOIN pipeline_artifact_observations o ON o.cycle_id=s.cycle_id AND o.provider=s.provider WHERE s.cycle_id=? ORDER BY s.provider,s.slot');
        $q->execute([$cycle]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    }catch(PDOException $error){
        // The status page remains available on installations predating delivery.
        if(!management_pipeline_missing_optional_table($db,$error,'pipeline_artifact_slots')&&!management_pipeline_missing_optional_table($db,$error,'pipeline_artifact_observations'))throw $error;
        try{
            $q=$db->prepare('SELECT provider,slot,state,artifact_id,updated_at FROM pipeline_artifact_slots WHERE cycle_id=? ORDER BY provider,slot');
            $q->execute([$cycle]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        }catch(PDOException $missingSlots){
            if(!management_pipeline_missing_optional_table($db,$missingSlots,'pipeline_artifact_slots'))throw $missingSlots;
            return [];
        }
    }
    if(!$rows)return [];
    $counter=static fn(int $expected):array=>['expected'=>$expected,'assigned'=>0,'received'=>0,'queued'=>0,'applying'=>0,'applied'=>0,'awaiting_results'=>0];
    $out=[];
    foreach(['google_play','steam'] as $provider)$out[$provider]=['mode'=>'artifact','receipts_observed'=>false,'observed_at'=>null,'collectors'=>$counter(60),'ranking_result'=>$provider==='steam'?$counter(1):null,'last_activity_at'=>null];
    foreach($rows as $row){
        $provider=$row['provider'];$slot=(int)$row['slot'];$state=$row['state'];
        if(!isset($out[$provider])||$slot<0||$slot>60||($slot===60&&$provider!=='steam')||!in_array($state,['pending','applying','done'],true))throw new RuntimeException('Unknown artifact delivery state');
        $delivery=&$out[$provider];$counts=&$delivery[$slot===60?'ranking_result':'collectors'];$counts['assigned']++;
        if((int)($row['observed_at']??0)>0){$delivery['receipts_observed']=true;$delivery['observed_at']=(int)$row['observed_at'];}
        $received=$row['artifact_id']!==null||in_array($state,['applying','done'],true);
        if($received)$counts['received']++;
        if($state==='done')$counts['applied']++;
        elseif($state==='applying')$counts['applying']++;
        elseif($received)$counts['queued']++;
        else $counts['awaiting_results']++;
        $delivery['last_activity_at']=max($delivery['last_activity_at']??0,(int)$row['updated_at']);
        unset($counts,$delivery);
    }
    foreach($out as &$delivery){
        if(!$delivery['receipts_observed'])foreach(['collectors','ranking_result'] as $kind){
            if($delivery[$kind]===null)continue;
            foreach(['received','queued','awaiting_results'] as $key)$delivery[$kind][$key]=null;
        }
    }
    unset($delivery);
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
    $settingsPath=dirname(__DIR__,2).'/catalog-migration/pipeline-settings.json';
    $settings=is_file($settingsPath)?json_decode((string)file_get_contents($settingsPath),true):[];
    $jobs=$settings['collector_jobs']??null;
    $jobs=is_int($jobs)&&$jobs>0&&$jobs<=60?$jobs:null;
    foreach(['google_play','steam'] as $provider){
        $result['stages'][$provider]=['state'=>'pending','workers'=>$jobs,'discovery'=>['pages_total'=>null,'pages_started'=>0,'pages_done'=>0,'identities_processed'=>0],'refresh'=>['batches_done'=>0,'batches_pending'=>0,'ids_scanned'=>0,'max_game_id'=>0,'scan_done'=>false],'deferred_observations'=>0,'run'=>null];
        $result['stages'][$provider]['delivery']=['mode'=>'legacy','receipts_observed'=>false,'observed_at'=>null,'collectors'=>null,'ranking_result'=>null,'last_activity_at'=>null];
    }
    $result['stages']['steam']['rankings']=['completed'=>0,'total'=>3];
    $result['stages']['index']=['state'=>'pending','pending_items'=>null,'search_pending'=>null,'growth_pending'=>null,'captured_at'=>null,'completed_at'=>null];
    if(!$cycle)return $result;
    $id=$cycle['id'];$position=array_search($cycle['state'],['play','steam','index','done'],true);
    foreach(management_pipeline_artifact_delivery($db,$id) as $provider=>$delivery)$result['stages'][$provider]['delivery']=$delivery;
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
        if(!array_key_exists($row['provider'],$result['stages'])||$row['provider']==='index')continue;
        $run=is_string($row['run_id'])&&preg_match('/^[1-9][0-9]{0,29}$/D',$row['run_id'])?$row['run_id']:null;
        $result['stages'][$row['provider']]['run']=['id'=>$run,'attempt'=>(int)$row['run_attempt'],'url'=>$run===null?null:'https://github.com/syzozpro/books-old/actions/runs/'.$run,'sha'=>$row['expected_sha'],'dispatched_at'=>(int)$row['dispatched_at']];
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
