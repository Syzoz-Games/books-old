<?php
declare(strict_types=1);
require_once __DIR__.'/trends-results.php';
function v2_trends_mapping_generation():string {
    $value=v2_query("SELECT source_generation FROM catalog_index_state WHERE name='niches' AND ready=1")->fetchColumn();
    if($value===false)throw new RuntimeException('Niche mappings are not ready');return (string)$value;
}

/** Bound derived storage by catalog size and recently used distinct flows. */
function v2_trends_prune_flows(int $keep,int $maxFlows=8,?int $maxMembers=null):array {
    if($maxFlows<1||$maxFlows>100||($maxMembers!==null&&$maxMembers<1))throw new InvalidArgumentException('Invalid flow cache budget');
    $lock='catalog_v2_trend_flow_prune';if((int)v2_query('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1)return ['state'=>'busy'];
    try{
        $maxMembers??=max(100000,2*(int)v2_query('SELECT COUNT(*) FROM games')->fetchColumn());
        $rows=v2_query("SELECT id,HEX(signature) signature,last_used_at,CAST(JSON_UNQUOTE(JSON_EXTRACT(summary,'$.total')) AS UNSIGNED) members FROM trend_flow_state ORDER BY id=? DESC,last_used_at DESC,id DESC",[$keep])->fetchAll();
        $seen=[];$kept=0;$members=0;$removed=0;
        foreach($rows as $row){
            $isKeep=(int)$row['id']===$keep;
            $retain=$isKeep||((!isset($seen[$row['signature']])||(int)$row['last_used_at']>=time()-3600)&&$kept<$maxFlows&&$members+(int)$row['members']<=$maxMembers&&(int)$row['last_used_at']>=time()-86400);
            if($retain){$seen[$row['signature']]=true;$kept++;$members+=(int)$row['members'];continue;}
            v2_query('DELETE FROM trend_flow_state WHERE id=?',[$row['id']]);$removed++;
        }
        return ['state'=>'ready','kept'=>$kept,'members'=>$members,'removed'=>$removed];
    }finally{v2_query('SELECT RELEASE_LOCK(?)',[$lock]);}
}

/** Persist derived membership/order, never a second copy of game metadata. */
function v2_trends_build_flow(array $plan,bool $includePreview=false,?callable $progress=null,bool $fresh=false):array {
    $d=catalog_v2_db();$compiled=v2_trends_compile($plan,time());$lock='trends-flow-'.substr($compiled['signature'],0,40);
    if((int)v2_query('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1)return ['state'=>'busy'];
    $isolation=null;
    try{
        if(!$d->inTransaction()){$isolation=$d->query('SELECT @@session.tx_isolation')->fetchColumn();$d->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');}
        $existing=v2_query('SELECT id FROM trend_flow_state WHERE signature=UNHEX(?) AND generation=? AND niche_generation=? AND index_version=2 AND created_at>=?',[$compiled['signature'],v2_trends_generation($compiled),v2_trends_mapping_generation(),time()-900])->fetchColumn();
        if(!$fresh&&$existing!==false)return ['state'=>'ready','flow_id'=>(int)$existing,'reused'=>true];
        foreach($plan['nodes'] as &$node)if($node['type']==='output')$node['options']['view']='groups';unset($node);
        $id=null;$buildGeneration=v2_trends_generation($compiled);
        if($progress)$progress('Selecting games and ordering niche groups');
        $firstPage=v2_trends_results($plan,[],null,function(array $compiled,array $summary)use($d,&$id,$buildGeneration,$progress,$fresh){
            $generation=v2_trends_generation($compiled);$niche=v2_trends_mapping_generation();
            if($generation!==$buildGeneration)throw new DomainException('Catalog changed while building the result index');
            if($fresh)$generation.=':refresh:'.bin2hex(random_bytes(6));
            $found=v2_query('SELECT id,created_at,index_version FROM trend_flow_state WHERE signature=UNHEX(?) AND generation=? AND niche_generation=?',[$compiled['signature'],$generation,$niche])->fetch();
            if(!$fresh&&$found&&(int)$found['index_version']===2&&(int)$found['created_at']>=time()-900){$id=(int)$found['id'];return;}
            if($found)v2_query('DELETE FROM trend_flow_state WHERE id=?',[$found['id']]);
            unset($summary['view'],$summary['seconds']);
            v2_query('INSERT INTO trend_flow_state(signature,generation,niche_generation,summary,created_at,last_used_at,index_version) VALUES(UNHEX(?),?,?,?,?,?,2)',[$compiled['signature'],$generation,$niche,json_encode($summary,JSON_THROW_ON_ERROR),time(),time()]);$id=(int)$d->lastInsertId();
            if($progress)$progress('Preparing game rankings');
            v2_trends_popularity('trend_filtered');
            if($progress)$progress('Saving result pages');
            v2_query('INSERT INTO trend_flow_members(flow_id,game_id,position,family_key,popularity) SELECT ?,f.id,f.position,f.family_key,p.score FROM trend_filtered f LEFT JOIN trend_popularity p ON p.id=f.id',[$id]);
            if($progress)$progress('Saving niche groups');
            $d->exec('DROP TEMPORARY TABLE IF EXISTS flow_group_popularity');
            $d->exec('CREATE TEMPORARY TABLE flow_group_popularity(family_key BIGINT PRIMARY KEY,popularity DOUBLE) ENGINE=InnoDB');
            $d->exec('INSERT INTO flow_group_popularity SELECT f.family_key,MAX(p.score) popularity FROM trend_filtered f JOIN trend_popularity p ON p.id=f.id GROUP BY f.family_key');
            v2_query('INSERT INTO trend_flow_groups(flow_id,family_key,position,game_count,latest,platforms,categories,representative_id,popularity) SELECT ?,s.family_key,s.position,s.games,s.latest,s.platforms,s.categories,s.representative_id,p.popularity FROM trend_stats s LEFT JOIN flow_group_popularity p ON p.family_key=s.family_key',[$id]);
            $d->exec('DROP TEMPORARY TABLE flow_group_popularity');
            if(v2_trends_generation($compiled)!==$buildGeneration)throw new DomainException('Catalog changed before result-index publication');
        });
        return ['state'=>'ready','flow_id'=>$id,'retention'=>v2_trends_prune_flows($id)]+($includePreview?['first_page'=>$firstPage]:[]);
    }finally{if($isolation!==null)$d->exec('SET SESSION TRANSACTION ISOLATION LEVEL '.str_replace('-',' ',$isolation));v2_query('SELECT RELEASE_LOCK(?)',[$lock]);}
}

/** Pages reuse derived IDs; filters reuse the shared canonical query logic. */
function v2_trends_cached_page(array $plan,array $options=[],?int $flowId=null):?array {
    $start=microtime(true);$options=v2_trends_options($options);
    $read=function(bool $searchReady)use($plan,$options,$start,$flowId){
    return v2_atomic(catalog_v2_db(),function()use($plan,$options,$start,$flowId){
        $d=catalog_v2_db();$compiled=v2_trends_compile($plan,time());
        $state=$flowId===null?v2_query('SELECT * FROM trend_flow_state WHERE signature=UNHEX(?) AND index_version=2 ORDER BY id DESC LIMIT 1',[$compiled['signature']])->fetch():v2_query('SELECT * FROM trend_flow_state WHERE id=? AND signature=UNHEX(?) AND index_version=2',[$flowId,$compiled['signature']])->fetch();
        if(!$state)return null;
        if((int)$state['last_used_at']<time()-60)v2_query('UPDATE trend_flow_state SET last_used_at=? WHERE id=?',[time(),(int)$state['id']]);
        if($options['q']!==''||$options['category']!==''||$options['release']!=='all'||(($compiled['view']!=='groups'||$options['group']!=='')&&$options['sort']==='latest'))return v2_trends_results($plan,$options,null,null,['id'=>(int)$state['id'],'index_version'=>(int)$state['index_version'],'summary'=>json_decode($state['summary'],true,128,JSON_THROW_ON_ERROR)]);
        $id=(int)$state['id'];$summary=json_decode($state['summary'],true,128,JSON_THROW_ON_ERROR);$summary['view']=$compiled['view'];$summary['snapshot_at']=(int)$state['created_at'];$summary['snapshot_id']=(int)$state['id'];$offset=$options['offset'];
        $summary['unused']=$compiled['unused'];foreach($summary['trace'] as $i=>&$step)$step['id']=$compiled['trace'][$i]['id'];unset($step);
        if($compiled['view']==='groups'&&$options['group']===''){
            $order=match($options['sort']){'popular'=>'c.popularity DESC,c.position','size'=>'c.game_count DESC,c.position','latest'=>'c.latest IS NULL,c.latest DESC,c.position',default=>'c.position'};
            $groups=v2_query('SELECT c.*,LOWER(HEX(n.source_id)) source_id,n.name,g.platform,g.category FROM trend_flow_groups c LEFT JOIN niche_families n ON n.id=c.family_key LEFT JOIN games g ON g.id=c.representative_id WHERE c.flow_id=? ORDER BY '.$order.' LIMIT 12 OFFSET '.$offset,[$id])->fetchAll();
            $members=[];$ids=[];$memberOrder=$options['sort']==='popular'?'popularity DESC,position':'position';
            // Each group reads at most six IDs using the family/position index.
            foreach($groups as $group){$rows=v2_query('SELECT game_id,position,popularity FROM trend_flow_members WHERE flow_id=? AND family_key=? ORDER BY '.$memberOrder.' LIMIT 6',[$id,$group['family_key']])->fetchAll();$members[$group['family_key']]=$rows;array_push($ids,...array_column($rows,'game_id'));}
            $cards=v2_trends_cards($ids);$out=[];
            foreach($groups as $group){
                $groupId=$group['source_id'];$preview=[];
                foreach($members[$group['family_key']] as $member){$card=$cards[$member['game_id']];$groupId??='single:'.$card['package'];$card['platform']=$card['platform']==='windows'?'steam':'mobile';$preview[]=array_merge($card,['position'=>$member['position'],'group_id'=>$groupId,'popularity'=>$options['sort']==='popular'?$member['popularity']:null]);}
                $out[]=['id'=>$groupId,'name'=>$group['name']??($preview[0]['title']??'Game'),'reason'=>'','position'=>(int)$group['position'],'games'=>(int)$group['game_count'],'matching'=>(int)$group['game_count'],'latest'=>$group['latest'],'popularity'=>$options['sort']==='popular'?$group['popularity']:null,'preview'=>$preview,'scope'=>(int)$group['platforms']>1?'Mobile + Steam':(($group['platform']??($preview[0]['platform']??''))==='windows'||($preview[0]['platform']??'')==='steam'?'Steam':'Mobile'),'category_label'=>(int)$group['categories']>1?'Across categories':($group['category']??'')];
            }
            $total=(int)$summary['groups'];$result=['groups'=>$out,'total'=>$total,'games'=>(int)$summary['total'],'offset'=>$offset,'next'=>$offset+count($out)<$total?$offset+count($out):null];
        }else{
            if($options['sort']==='latest')return null;
            $where='m.flow_id=?';$args=[$id];$total=(int)$summary['total'];
            if($options['group']!==''){
                if(str_starts_with($options['group'],'single:')){$where.=' AND m.family_key<0 AND g.package=?';$args[]=substr($options['group'],7);}
                else{$where.=' AND m.family_key=(SELECT id FROM niche_families WHERE source_id=UNHEX(?))';$args[]=$options['group'];}
                $total=(int)v2_query('SELECT COUNT(*) FROM trend_flow_members m JOIN games g ON g.id=m.game_id WHERE '.$where,$args)->fetchColumn();
            }
            $rows=v2_query('SELECT m.game_id,m.position,m.popularity,LOWER(HEX(n.source_id)) source_id FROM trend_flow_members m JOIN games g ON g.id=m.game_id LEFT JOIN niche_families n ON n.id=m.family_key WHERE '.$where.' ORDER BY '.($options['sort']==='popular'?'m.popularity DESC,m.position':'m.position').' LIMIT 100 OFFSET '.$offset,$args)->fetchAll();
            $cards=v2_trends_cards(array_column($rows,'game_id'));$items=[];
            foreach($rows as $row){$card=$cards[$row['game_id']];$card['platform']=$card['platform']==='windows'?'steam':'mobile';$items[]=array_merge($card,['position'=>$row['position'],'group_id'=>$row['source_id']??('single:'.$card['package']),'popularity'=>$options['sort']==='popular'?$row['popularity']:null]);}
            $result=['items'=>$items,'total'=>$total,'offset'=>$offset,'next'=>$offset+count($items)<$total?$offset+count($items):null];
        }
        $summary['seconds']=round(microtime(true)-$start,3);return ['summary'=>$summary]+$result;
    });
    };
    return $options['q']!==''?v2_search_snapshot($read):$read(false);
}
