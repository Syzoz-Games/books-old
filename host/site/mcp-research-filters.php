<?php
declare(strict_types=1);
/** MCP-only filters: reuse canonical browsing, without changing website queries. */
function mcp_research_filter_definitions():array {
 $count=['type'=>'integer','minimum'=>0,'maximum'=>9007199254740991];
 $score=['type'=>'number','minimum'=>0,'maximum'=>5];
 return ['min_installs'=>$count,'max_installs'=>$count,'min_rating_count'=>$count,'max_rating_count'=>$count,'min_rating'=>$score,'max_rating'=>$score,
  'is_free'=>['type'=>'boolean','description'=>'Only known true/false values match; unknown is excluded.'],
  'has_ads'=>['type'=>'boolean','description'=>'Saved ads declaration, not proof of runtime ad behavior.'],
  'has_iap'=>['type'=>'boolean','description'=>'Saved in-app purchase declaration.'],
  'release_basis'=>['type'=>'string','enum'=>['store','first_build','catalog','unknown','update','recorded'],'description'=>'store means a reported release date; other values are explicitly labeled fallbacks.'],
  'metrics_within_days'=>['type'=>'integer','minimum'=>1,'maximum'=>365,'description'=>'Requires a saved metrics observation within this many days. Does not refresh.']];
}
function mcp_research_filters(array $args):array {
 $filters=array_intersect_key($args,mcp_research_filter_definitions());
 foreach(['installs','rating_count','rating'] as $field)if(isset($filters['min_'.$field],$filters['max_'.$field])&&$filters['min_'.$field]>$filters['max_'.$field])throw new InvalidArgumentException('Minimum exceeds maximum for '.$field.'.');
 return $filters;
}
/** Add exact predicates before pagination, with one-to-one joins only. */
function mcp_research_filter_sql(string $base,array &$values,array $filters):string {
 if(!$filters)return $base;
 $joins='';$where=[];
 $metrics=array_intersect_key($filters,array_flip(['min_installs','max_installs','min_rating','max_rating','min_rating_count','max_rating_count','metrics_within_days']));
 if($metrics)$joins.=' JOIN game_metrics fm ON fm.game_id=g.id';
 if(array_intersect_key($filters,array_flip(['is_free','has_ads','has_iap'])))$joins.=' JOIN game_commerce fc ON fc.game_id=g.id';
 foreach(['installs','rating','rating_count'] as $field)foreach(['min'=>'>=','max'=>'<='] as $prefix=>$op)if(array_key_exists($prefix.'_'.$field,$filters)){$where[]='fm.'.$field.$op.'?';$values[]=$filters[$prefix.'_'.$field];}
 foreach(['is_free'=>'is_free','has_ads'=>'ads_supported','has_iap'=>'iap'] as $key=>$field)if(array_key_exists($key,$filters)){$where[]='fc.'.$field.'=?';$values[]=(int)$filters[$key];}
 if(isset($filters['release_basis'])){$where[]='g.release_basis=?';$values[]=$filters['release_basis'];}
 if(isset($filters['metrics_within_days'])){$now=time();$where[]='fm.metrics_checked_at BETWEEN ? AND ?';array_push($values,$now-$filters['metrics_within_days']*86400,$now);}
 $pos=strpos($base,' WHERE ');
 $base=$pos===false?$base.$joins:substr($base,0,$pos).$joins.substr($base,$pos);
 return $base.($pos===false?' WHERE ':' AND ').implode(' AND ',$where);
}
function mcp_research_filtered_search(array $params,array $filters):array {
 return v2_games($params,function(PDO $db,string $base,string $countBase,array $values,string $order,?array $collection)use($params,$filters):array {
  // Remove global index hints when filters can select a smaller indexed range.
  $base=str_replace([' FORCE INDEX(most_rated) STRAIGHT_JOIN',' FORCE INDEX(most_installed) STRAIGHT_JOIN'],' JOIN',$base);
  $countValues=$values;$countBase=mcp_research_filter_sql($countBase,$countValues,$filters);
  $base=mcp_research_filter_sql($base,$values,$filters);
  $q=$db->prepare('SELECT COUNT(*)'.$countBase);$q->execute($countValues);$total=(int)$q->fetchColumn();
  $page=$params['page'];$extras=mcp_research_sort_extras($params['order']);
  $q=$db->prepare('SELECT g.id'.$extras.$base.' ORDER BY '.$order.' LIMIT 100 OFFSET '.(($page-1)*100));$q->execute($values);$ranked=$q->fetchAll(PDO::FETCH_ASSOC);
  return ['games'=>mcp_research_cards($db,$ranked),'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/100)),'page_size'=>100,'collection'=>$collection,'applied_filters'=>$filters,'total_scope'=>'saved_catalog_matching_filters','note'=>'Filters apply before pagination. Missing metrics do not satisfy numeric filters. Country filters select saved rating coverage; sorting still uses the canonical game metric.'];
 });
}
function mcp_research_sort_extras(string $sort):string {
 if(in_array($sort,['growth','new_growth'],true))return ',gr.daily_rate growth_per_day,gr.gained growth_installs,gr.days growth_days,gr.observed_at growth_checked_at,gr.previous_at growth_started_at,'.($sort==='new_growth'?7:30).' growth_window_days';
 return in_array($sort,['steam_wishlists','steam_new','steam_sales'],true)?',sr.position steam_rank':'';
}
function mcp_research_cards(PDO $db,array $ranked):array {
 if(!$ranked)return [];
 $q=$db->prepare('SELECT * FROM catalog_cards WHERE id IN ('.implode(',',array_fill(0,count($ranked),'?')).')');$q->execute(array_column($ranked,'id'));$by=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'id');$out=[];
 foreach($ranked as $row)if(isset($by[$row['id']]))$out[]=mcp_catalog_card(array_merge($by[$row['id']],$row));
 return $out;
}
