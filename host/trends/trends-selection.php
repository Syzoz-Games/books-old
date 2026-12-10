<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/browse.php';

function v2_trends_compile(array $plan,int $now):array {
    $home=dirname(__DIR__);
    foreach($plan['nodes']??[] as $i=>$node)if(($node['options']??null)===[])$plan['nodes'][$i]['options']=(object)[];
    $process=proc_open([$home.'/trends-runtime/bin/python',__DIR__.'/trends-compile.py'],[0=>['pipe','r'],1=>['pipe','w'],2=>['file',__DIR__.'/trends-compile-errors.log','a']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Unable to validate analysis');
    $ordered=catalog_v2_db()->query('SELECT s.source FROM trend_source_state s WHERE (s.refresh_after IS NULL OR s.refresh_after>UNIX_TIMESTAMP()) AND NOT EXISTS(SELECT 1 FROM trend_source_dirty q WHERE q.source=s.source)')->fetchAll(PDO::FETCH_COLUMN);
    fwrite($pipes[0],json_encode(['plan'=>$plan,'now'=>$now,'ordered_sources'=>$ordered],JSON_THROW_ON_ERROR));fclose($pipes[0]);
    $raw=stream_get_contents($pipes[1],1000001);fclose($pipes[1]);$code=proc_close($process);
    $compiled=json_decode($raw,true,128,JSON_THROW_ON_ERROR);
    if($code!==0||isset($compiled['error']))throw new InvalidArgumentException($compiled['error']??'Invalid analysis');
    // Reuse the catalog query builder: identical filters, eligibility and ordering.
    $catalogs=[];$args=[];
    foreach($compiled['catalogs']??[] as $name=>$request){
        if(!preg_match('/^[a-z][a-z0-9_]{0,39}$/D',$name))throw new LogicException('Invalid catalog block');
        v2_games_query($request,function($db,$base,$countBase,$values,$order,$collection)use(&$catalogs,&$args,$name){
            if(str_contains($base,'search_candidates')){
                $search='studio_search_'.$name;
                $db->exec('DROP TEMPORARY TABLE IF EXISTS '.$search);
                $db->exec('CREATE TEMPORARY TABLE '.$search.'(game_id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
                $db->exec('INSERT INTO '.$search.' SELECT game_id FROM search_candidates');
                $base=str_replace('search_candidates',$search,$base);
            }
            $catalogs[]='catalog_'.$name.' AS (SELECT g.id,ROW_NUMBER() OVER(ORDER BY '.$order.') position'.$base.')';
            array_push($args,...$values);return [];
        });
    }
    if($catalogs){
        $compiled['sql']='with '.implode(',',$catalogs).','.substr($compiled['sql'],5);
        $compiled['args']=array_merge($args,$compiled['args']);
    }
    return $compiled;
}

/** Read-through relations: metadata is never persisted a second time. */
function v2_trends_relations():string {
    return "trend_games AS (
      SELECT g.id,g.package,g.package package_order,g.title,g.developer,
        CASE WHEN g.platform='windows' THEN 'steam' ELSE 'mobile' END platform,
        g.category,g.is_upcoming upcoming,g.release_ts,m.installs,m.rating,m.rating_count,
        w.position wishlist,s.position sales,r.position releases,h.daily_rate growth
      FROM games g
      LEFT JOIN game_metrics m ON m.game_id=g.id
      LEFT JOIN store_rankings w ON w.game_id=g.id AND w.list='popularwishlistfile'
      LEFT JOIN store_rankings s ON s.game_id=g.id AND s.list='popularetopsellerfile'
      LEFT JOIN store_rankings r ON r.game_id=g.id AND r.list='popularnewrelisesfile'
      LEFT JOIN growth_rates h ON h.game_id=g.id AND h.window_days=30
    ),trend_tags AS (
      SELECT gf.game_id,f.label name FROM game_facets gf JOIN facets f ON f.id=gf.facet_id WHERE f.kind='tag'
    )";
}

function v2_trends_prefix(array $compiled):string {
    if(!str_starts_with($compiled['sql'],'with '))throw new LogicException('Invalid compiled query');
    return 'WITH '.v2_trends_relations().','.substr($compiled['sql'],5);
}

function v2_trends_select(array $compiled):int {
    $d=catalog_v2_db();
    foreach($compiled['sources']??[] as $name=>$source){
        if(!preg_match('/^[a-z][a-z0-9_]{0,39}$/D',$name))throw new LogicException('Invalid compiled source');
        $kind=$source['kind'];$count=$source['count'];
        if(!in_array($kind,['installs','most_rated'],true)||!is_int($count)||$count<1||$count>10000)throw new LogicException('Invalid source bounds');
        $metric=$kind==='installs'?'installs':'rating_count';
        $index=$kind==='installs'?'most_installed':'most_rated';
        $base=' FROM game_metrics m FORCE INDEX('.$index.') STRAIGHT_JOIN games g ON g.id=m.game_id WHERE '.($kind==='installs'?"g.platform='mobile'":'m.rating_count IS NOT NULL');
        $rows=v2_metric_page($base,[],$metric,0,$count);
        $table='trend_source_'.$name;
        $d->exec('DROP TEMPORARY TABLE IF EXISTS '.$table);
        $d->exec('CREATE TEMPORARY TABLE '.$table.'(id INT UNSIGNED PRIMARY KEY,position BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
        foreach(array_chunk($rows,500,true) as $batch){
            $values=[];foreach($batch as $position=>$row){$values[]=$row['id'];$values[]=$position+1;}
            $q=$d->prepare('INSERT INTO '.$table.' VALUES '.implode(',',array_fill(0,count($batch),'(?,?)')));$q->execute($values);
        }
    }
    $d->exec('DROP TEMPORARY TABLE IF EXISTS trend_selected');
    $d->exec('CREATE TEMPORARY TABLE trend_selected(id INT UNSIGNED PRIMARY KEY,position BIGINT UNSIGNED NOT NULL,KEY position_order(position,id)) ENGINE=InnoDB');
    $q=$d->prepare('INSERT INTO trend_selected(id,position) '.v2_trends_prefix($compiled).' SELECT id,position FROM '.$compiled['final']);
    $q->execute($compiled['args']);
    return $q->rowCount();
}
