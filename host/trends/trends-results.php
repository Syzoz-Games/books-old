<?php
declare(strict_types=1);
require_once __DIR__.'/trends-selection.php';
require_once __DIR__.'/generation.php';
require_once __DIR__.'/niche-read.php';
require_once __DIR__.'/search-snapshot.php';

function v2_trends_ascii(string $column):string {
    $sql="CONVERT(COALESCE(".$column.",'') USING utf8mb4)";
    foreach(range('A','Z') as $c)$sql="REPLACE(".$sql.",'".$c."','".strtolower($c)."')";
    return '('.$sql.' COLLATE utf8mb4_bin)';
}

function v2_trends_options(array $options):array {
    $options+=['offset'=>0,'q'=>'','category'=>'','group'=>'','sort'=>'flow','release'=>'all'];
    if(!is_int($options['offset'])||$options['offset']<0||$options['offset']>10000000)throw new InvalidArgumentException('Invalid offset');
    foreach(['q','category','group'] as $field)if(!is_string($options[$field])||strlen($options[$field])>250||!preg_match('//u',$options[$field])||str_contains($options[$field],"\0"))throw new InvalidArgumentException('Invalid filter');
    if($options['group']!==''&&!preg_match('/^[a-f0-9]{20}$/D',$options['group'])&&(!str_starts_with($options['group'],'single:')||strlen($options['group'])<=7))throw new InvalidArgumentException('Invalid group');
    if(!in_array($options['sort'],['flow','latest','size','popular'],true)||!in_array($options['release'],['all','7','30','90','upcoming'],true))throw new InvalidArgumentException('Invalid result filter');
    return $options;
}

function v2_trends_trace(array $compiled,int $selected):array {
    $parts=[];$counts=[];
    foreach($compiled['trace'] as $step)$counts[$step['relation']]=$step['count_sql']??('(SELECT COUNT(*) FROM '.$step['relation'].')');
    $counts[$compiled['final']]=(string)$selected;
    foreach($compiled['trace'] as $step)if($step['relation']===$compiled['final']&&$step['type']==='output'&&$step['input_relation'])$counts[$step['input_relation']]=(string)$selected;
    foreach($compiled['trace'] as $i=>$step){$input=$step['input_relation'];$parts[]='SELECT '.$i.' idx,'.($input?($counts[$input]??('(SELECT COUNT(*) FROM '.$input.')')):'NULL').' input,'.$counts[$step['relation']].' output,'.$step['missing_sql'].' missing';}
    $q=v2_query(v2_trends_prefix($compiled).' '.implode(' UNION ALL ',$parts),$compiled['args']);$result=[];
    foreach($q as $row){$step=$compiled['trace'][$row['idx']];$result[]=['id'=>$step['id'],'type'=>$step['type'],'input'=>$row['input']===null?null:(int)$row['input'],'output'=>(int)$row['output'],'missing'=>(int)$row['missing'],'order'=>$step['order']];}
    return $result;
}

function v2_trends_cards(array $ids):array {
    if(!$ids)return [];
    $cards=array_column(v2_hydrate_cards($ids),null,'id');
    $q=v2_query('SELECT g.id,g.is_upcoming upcoming,w.position wishlist,s.position sales,r.position releases,h.daily_rate growth,h.previous_at growth_first,h.observed_at growth_last,h.gained growth_delta FROM games g LEFT JOIN store_rankings w ON w.game_id=g.id AND w.list=\'popularwishlistfile\' LEFT JOIN store_rankings s ON s.game_id=g.id AND s.list=\'popularetopsellerfile\' LEFT JOIN store_rankings r ON r.game_id=g.id AND r.list=\'popularnewrelisesfile\' LEFT JOIN growth_rates h ON h.game_id=g.id AND h.window_days=30 WHERE g.id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids);
    foreach($q as $row){$id=$row['id'];$cards[$id]=array_merge($cards[$id],$row,['available'=>1,'metrics_at'=>$cards[$id]['metrics_checked_at']??null]);}
    return $cards;
}

/** The relation is internal SQL containing selected game IDs, never user input. */
function v2_trends_popularity(string $selection):void {
    $d=catalog_v2_db();
        $d->exec('DROP TEMPORARY TABLE IF EXISTS trend_popularity');
        $d->exec('CREATE TEMPORARY TABLE trend_popularity(id INT UNSIGNED PRIMARY KEY,score DOUBLE) ENGINE=InnoDB');
        {
            $signals=["SELECT s.id,CUME_DIST() OVER(ORDER BY m.installs) score FROM {$selection} s JOIN games g ON g.id=s.id JOIN game_metrics m ON m.game_id=s.id WHERE g.platform='mobile' AND m.installs>0"];
            foreach(['popularwishlistfile','popularetopsellerfile','popularnewrelisesfile'] as $list)$signals[]="SELECT s.id,CUME_DIST() OVER(ORDER BY r.position DESC) score FROM {$selection} s JOIN store_rankings r ON r.game_id=s.id AND r.list='".$list."' WHERE r.position>0";
            $d->exec('INSERT INTO trend_popularity SELECT id,MAX(score) FROM ('.implode(' UNION ALL ',$signals).') signals GROUP BY id');
        }
}

/** All permanent data comes from the canonical tables; request tables contain IDs/order only. */
function v2_trends_results(array $plan,array $options=[],?int $now=null,?Closure $capture=null,?array $indexed=null):array {
    $start=microtime(true);$now??=time();$options=v2_trends_options($options);
    $read=function(bool $searchReady)use($plan,$options,$now,$start,$capture,$indexed){
    return v2_atomic(catalog_v2_db(),function()use($plan,$options,$now,$start,$capture,$indexed,$searchReady){
        $compiled=v2_trends_compile($plan,$now);
        $d=catalog_v2_db();$selection=$indexed?'(SELECT game_id id,position,popularity FROM trend_flow_members WHERE flow_id='.(int)$indexed['id'].')':'trend_selected';
        $selected=$indexed?(int)$indexed['summary']['total']:v2_trends_select($compiled);
        if(defined('TRENDS_PROFILE'))fwrite(STDERR,'selection '.round(microtime(true)-$start,3)."\n");
        if($indexed){
            $summary=$indexed['summary'];$summary['index_generation']=v2_catalog_generation();$summary['view']=$compiled['view'];$summary['unused']=$compiled['unused'];
            foreach($summary['trace'] as $i=>&$step)$step['id']=$compiled['trace'][$i]['id'];unset($step);
        }else{
        $summary=['version'=>5,'built'=>$now,'analyzed'=>$now,'index_generation'=>v2_catalog_generation(),'rankings'=>[],
          'total'=>$selected,'categories'=>$d->query("SELECT DISTINCT g.category FROM {$selection} s JOIN games g ON g.id=s.id WHERE g.category IS NOT NULL AND g.category<>'' ORDER BY g.category")->fetchAll(PDO::FETCH_COLUMN),
          'view'=>$compiled['view'],'mode'=>$compiled['mode'],'unused'=>$compiled['unused'],'trace'=>v2_trends_trace($compiled,$selected)];
        foreach($d->query('SELECT list,MAX(snapshot_at) snapshot,COUNT(*) games FROM store_rankings GROUP BY list') as $rank)$summary['rankings'][$rank['list']]=$rank;
        $summary['rankings']['published']=(int)$d->query('SELECT MAX(snapshot_at) FROM store_rankings')->fetchColumn();
        }
        $unfiltered=$options['q']===''&&$options['category']===''&&$options['group']===''&&$options['release']==='all';
        if(!$indexed)$summary['groups']=($unfiltered&&$summary['view']==='groups')?null:(int)$d->query('SELECT COUNT(DISTINCT COALESCE(nm.family_id,-CAST(s.id AS SIGNED))) FROM '.$selection.' s LEFT JOIN niche_members nm ON nm.game_id=s.id')->fetchColumn();
        if(defined('TRENDS_PROFILE'))fwrite(STDERR,'summary '.round(microtime(true)-$start,3)."\n");
        $storedPopularity=$indexed&&($indexed['index_version']??0)>=2;
        if($options['sort']==='popular'&&!$storedPopularity)v2_trends_popularity($selection);
        $popularity=$options['sort']!=='popular'?'NULL':($storedPopularity?'s.popularity':'p.score');
        $popularityJoin=$options['sort']==='popular'&&!$storedPopularity?' LEFT JOIN trend_popularity p ON p.id=s.id':'';
        $where=[];$args=[];$searchJoin='';
        if($searchReady&&$options['q']!==''&&v2_search_candidates($options['q']))$searchJoin=' JOIN search_candidates sc ON sc.game_id=s.id';
        if($options['release']==='upcoming')$where[]='g.is_upcoming=1';
        elseif($options['release']!=='all'){$where[]='g.is_upcoming=0 AND g.release_ts BETWEEN ? AND ?';array_push($args,$now-(int)$options['release']*86400,$now);}
        if($options['q']!==''){
            $where[]='('.implode(' OR ',array_map(fn($f)=>v2_trends_ascii('g.'.$f)." LIKE ? ESCAPE '\\\\'",['title','developer','package'])).')';
            $literal='%'.strtr(strtolower($options['q']),['\\'=>'\\\\','%'=>'\\%','_'=>'\\_']).'%';array_push($args,$literal,$literal,$literal);
        }
        if($options['category']!==''){$where[]='BINARY g.category=BINARY ?';$args[]=$options['category'];}
        if($options['group']!==''){
            if(preg_match('/^[a-f0-9]{20}$/D',$options['group'])){$where[]='nm.family_id=(SELECT id FROM niche_families WHERE source_id=UNHEX(?))';$args[]=$options['group'];}
            elseif(str_starts_with($options['group'],'single:')){$where[]='nm.family_id IS NULL AND g.package=?';$args[]=substr($options['group'],7);}
            else throw new InvalidArgumentException('Invalid group');
        }
        $d->exec('DROP TEMPORARY TABLE IF EXISTS trend_filtered');
        $d->exec('CREATE TEMPORARY TABLE trend_filtered(id INT UNSIGNED PRIMARY KEY,position BIGINT UNSIGNED NOT NULL,family_key BIGINT NOT NULL,popularity DOUBLE,KEY group_order(family_key,position)) ENGINE=InnoDB');
        v2_query('INSERT INTO trend_filtered SELECT s.id,s.position,COALESCE(nm.family_id,-CAST(s.id AS SIGNED)),'.$popularity.' FROM '.$selection.' s'.$searchJoin.($unfiltered?'':' JOIN games g ON g.id=s.id').' LEFT JOIN niche_members nm ON nm.game_id=s.id'.$popularityJoin.($where?' WHERE '.implode(' AND ',$where):''),$args);
        if(defined('TRENDS_PROFILE'))fwrite(STDERR,'filtered '.round(microtime(true)-$start,3)."\n");
        $total=(int)$d->query('SELECT COUNT(*) FROM trend_filtered')->fetchColumn();$offset=$options['offset'];
        $rowOrder=match($options['sort']){'popular'=>'f.popularity IS NULL,f.popularity DESC,f.position','latest'=>'g.release_ts IS NULL,g.release_ts DESC,f.position',default=>'f.position'};
        if($summary['view']==='groups'&&$options['group']===''){
            $d->exec('DROP TEMPORARY TABLE IF EXISTS trend_stats');
            v2_query('CREATE TEMPORARY TABLE trend_stats AS SELECT f.family_key,MIN(f.position) position,COUNT(*) games,MAX(CASE WHEN g.is_upcoming=0 AND g.release_ts<=? THEN g.release_ts END) latest,MAX(f.popularity) popularity,COUNT(DISTINCT g.platform) platforms,MIN(g.platform) platform,COUNT(DISTINCT NULLIF(g.category,\'\')) categories,MIN(NULLIF(g.category,\'\')) category,MIN(CASE WHEN g.category IS NOT NULL AND g.category<>\'\' THEN g.id END) representative_id FROM trend_filtered f JOIN games g ON g.id=f.id GROUP BY f.family_key',[$now]);
            $order=match($options['sort']){'size'=>'s.games DESC,s.position','latest'=>'s.latest IS NULL,s.latest DESC,s.position','popular'=>'s.popularity IS NULL,s.popularity DESC,s.position',default=>'s.position'};
            $groups=$d->query('SELECT s.*,LOWER(HEX(n.source_id)) source_id,n.name FROM trend_stats s LEFT JOIN niche_families n ON n.id=s.family_key ORDER BY '.$order.' LIMIT 12 OFFSET '.$offset)->fetchAll();
            $previews=[];$allIds=[];
            if($groups){
                $keys=array_column($groups,'family_key');$previewOrder=$options['sort']==='popular'?'popularity IS NULL,popularity DESC,position':'position';
                $q=v2_query('SELECT id,family_key,position,popularity FROM (SELECT f.*,ROW_NUMBER() OVER(PARTITION BY family_key ORDER BY '.$previewOrder.') member_position FROM trend_filtered f WHERE family_key IN ('.implode(',',array_fill(0,count($keys),'?')).')) members WHERE member_position<=6 ORDER BY family_key,member_position',$keys);
                foreach($q as $row){$previews[$row['family_key']][]=$row;$allIds[]=$row['id'];}
            }
            $cards=v2_trends_cards($allIds);$out=[];
            foreach($groups as $group){
                $id=$group['source_id'];$preview=[];
                foreach($previews[$group['family_key']]??[] as $member){$card=$cards[$member['id']];$id??='single:'.$card['package'];$card['platform']=$card['platform']==='windows'?'steam':'mobile';$preview[]=array_merge($card,['position'=>$member['position'],'group_id'=>$id,'popularity'=>$member['popularity']]);}
                $out[]=['id'=>$id,'name'=>$group['name']??($preview[0]['title']??'Game'),'reason'=>'','position'=>(int)$group['position'],'games'=>(int)$group['games'],'matching'=>(int)$group['games'],'latest'=>$group['latest'],'popularity'=>$group['popularity'],'preview'=>$preview,'scope'=>(int)$group['platforms']>1?'Mobile + Steam':($group['platform']==='windows'?'Steam':'Mobile'),'category_label'=>(int)$group['categories']>1?'Across categories':($group['category']??'')];
            }
            $count=(int)$d->query('SELECT COUNT(*) FROM trend_stats')->fetchColumn();if($summary['groups']===null)$summary['groups']=$count;
            $result=['groups'=>$out,'total'=>$count,'games'=>$total,'offset'=>$offset,'next'=>$offset+count($out)<$count?$offset+count($out):null];
        }else{
            $rows=$d->query('SELECT f.id,f.position,f.popularity,f.family_key,LOWER(HEX(n.source_id)) source_id FROM trend_filtered f JOIN games g ON g.id=f.id LEFT JOIN niche_families n ON n.id=f.family_key ORDER BY '.$rowOrder.' LIMIT 100 OFFSET '.$offset)->fetchAll();
            $cards=v2_trends_cards(array_column($rows,'id'));$items=[];
            foreach($rows as $row){$card=$cards[$row['id']];$card['platform']=$card['platform']==='windows'?'steam':'mobile';$items[]=array_merge($card,['position'=>$row['position'],'group_id'=>$row['source_id']??('single:'.$card['package']),'popularity'=>$row['popularity']]);}
            $result=['items'=>$items,'total'=>$total,'offset'=>$offset,'next'=>$offset+count($items)<$total?$offset+count($items):null];
        }
        if(defined('TRENDS_PROFILE'))fwrite(STDERR,'result '.round(microtime(true)-$start,3)."\n");
        $summary['seconds']=round(microtime(true)-$start,3);if($capture)$capture($compiled,$summary);return ['summary'=>$summary]+$result;
    });
    };
    return $options['q']!==''?v2_search_snapshot($read):$read(false);
}
