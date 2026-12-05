<?php
declare(strict_types=1);
require_once __DIR__.'/mcp-country-filter.php';
require_once __DIR__.'/mcp-research-filters.php';

/** Read-only discovery tools. Loading definitions never opens the database. */
function mcp_discovery_tool_definitions():array {
 $platform=['type'=>'string','enum'=>['all','android','steam'],'default'=>'all'];
 $page=['type'=>'integer','minimum'=>1,'maximum'=>10000,'default'=>1];
 $defs=[
  ['name'=>'competitor_candidates','description'=>'Find possible comparison games around a saved anchor using an explicit literal query in title, package or developer. Reads at most 1000 indexed candidates plus 1000 pending edits, then applies saved filters and ranks only that bounded pool. Not semantic similarity, verified competition, a Trends group, or a globally complete top list when truncated. Narrow the query if coverage is incomplete.','inputSchema'=>['type'=>'object','properties'=>['package'=>['type'=>'string','maxLength'=>250],'query'=>['type'=>'string','minLength'=>3,'maxLength'=>80],'platform'=>['type'=>'string','enum'=>['all','android','steam'],'description'=>'Defaults to the anchor platform.'],'category'=>['type'=>'string','maxLength'=>330,'description'=>'Defaults to the anchor category. Pass game for all categories.'],'countries'=>mcp_country_schema(),'availability'=>['type'=>'string','enum'=>['all','live','removed'],'default'=>'all'],'sort'=>['type'=>'string','enum'=>['rating_count_desc','installs_desc','rating_desc','created'],'default'=>'rating_count_desc'],'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>50,'default'=>20]],'required'=>['package','query'],'additionalProperties'=>false]],
  ['name'=>'trend_candidates','description'=>'Find saved research candidates using precomputed Android install growth (7/30 days) or the current Steam top-seller list. All means Android growth. This does not run Trends, rebuild groups, refresh stores, or prove future demand. Steam results are current rank, not historical rank growth.','inputSchema'=>['type'=>'object','properties'=>['countries'=>mcp_country_schema(),'platform'=>$platform,'days'=>['type'=>'integer','enum'=>[7,30],'default'=>7],'category'=>['type'=>'string','maxLength'=>330],'availability'=>['type'=>'string','enum'=>['all','live','removed'],'default'=>'all'],'page'=>$page],'additionalProperties'=>false]],
  ['name'=>'filter_options','description'=>'Read valid catalog category IDs, saved rating countries or Steam engine names with pagination and a text filter. Uses the saved category/facet dictionary, not a catalog scan. Pass category IDs unchanged to search_games. Engines apply to Steam only; platform=all returns Steam engines. Counts of options are not game counts.','inputSchema'=>['type'=>'object','properties'=>['platform'=>$platform,'kind'=>['type'=>'string','enum'=>['categories','engines','countries'],'default'=>'categories'],'query'=>['type'=>'string','maxLength'=>100],'page'=>$page,'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100,'default'=>100]],'additionalProperties'=>false]],
  ['name'=>'catalog_freshness','description'=>'Read saved collection/indexing progress from bounded operational records. Does not refresh anything or claim every game was checked recently. Per-game metric timestamps remain authoritative. No secrets, host paths, or worker credentials are returned.','inputSchema'=>['type'=>'object','properties'=>new stdClass(),'additionalProperties'=>false]],
 ];
 foreach($defs as &$d){$d['annotations']=['readOnlyHint'=>true,'destructiveHint'=>false,'idempotentHint'=>true,'openWorldHint'=>false];$d['securitySchemes']=[['type'=>'oauth2','scopes'=>['catalog:read']]];$d['_meta']=['securitySchemes'=>$d['securitySchemes']];}unset($d);
 return $defs;
}
function mcp_discovery_int(mixed $value,int $min,int $max):int {
 if(!is_int($value)||$value<$min||$value>$max)throw new InvalidArgumentException('Integer outside allowed range.');return $value;
}
function mcp_discovery_platform(mixed $platform):string {
 if(!is_string($platform)||!in_array($platform,['all','android','steam'],true))throw new InvalidArgumentException('Supported platforms: all, android, steam.');return ['all'=>'all','android'=>'mobile','steam'=>'windows'][$platform];
}
function mcp_discovery_check_keys(array $args,array $allowed):void {
 foreach($args as $key=>$value)if(!in_array($key,$allowed,true))throw new InvalidArgumentException('Unknown argument: '.$key);
}
function mcp_discovery_call_tool(string $name,array $args):array {
 if($name==='competitor_candidates')return mcp_discovery_competitors($args);
 if($name==='trend_candidates'){
  mcp_discovery_check_keys($args,['platform','days','category','availability','page','countries']);
  $platform=mcp_discovery_platform($args['platform']??'all');$days=mcp_discovery_int($args['days']??7,7,30);if(!in_array($days,[7,30],true))throw new InvalidArgumentException('Supported growth windows: 7 or 30 days.');
  $search=$args;unset($search['days']);$search['platform']=$platform==='windows'?'steam':'android';$search['sort']=$platform==='windows'?'steam_sales':($days===7?'new_growth':'growth');
  $result=mcp_catalog_call_tool('search_games',$search);
  $result['scope_note']=$platform==='windows'?'Current Steam top-seller snapshot; the requested days do not represent historical ranking growth.':'Android games ranked by saved observed install growth; missing observations are not zero. Inspect game_history before drawing conclusions.';
  $result['trends_rebuild']=false;return $result;
 }
 if($name==='filter_options'){
  mcp_discovery_check_keys($args,['platform','kind','query','page','limit']);
  $platform=mcp_discovery_platform($args['platform']??'all');$kind=$args['kind']??'categories';if(!is_string($kind)||!in_array($kind,['categories','engines','countries'],true))throw new InvalidArgumentException('Invalid filter option kind.');
  $query=$args['query']??'';if(!is_string($query)||strlen($query)>400||!preg_match('//u',$query)||preg_match('/[\p{Cc}\p{Cf}]/u',$query))throw new InvalidArgumentException('Invalid filter option query.');
  $page=mcp_discovery_int($args['page']??1,1,10000);$limit=mcp_discovery_int($args['limit']??100,1,100);
  require_once mcp_home().'/catalog-migration/filter-options.php';
  $effectivePlatform=$kind==='engines'&&$platform==='all'?'windows':$platform;
  $options=$kind==='categories'?v2_categories($platform):array_map(fn($name)=>['id'=>$name,'title'=>$name],v2_engines($effectivePlatform));
  if($kind==='countries'){require_once mcp_home().'/catalog-migration/browse.php';$effectivePlatform='all';$options=array_merge([['id'=>'all','title'=>'All'],['id'=>'none','title'=>'None']],array_map(fn($r)=>['id'=>$r['code'],'title'=>$r['name']],v2_country_options()));}
  $query=trim($query);if($query!=='')$options=array_values(array_filter($options,fn($option)=>stripos($option['id'],$query)!==false||stripos($option['title'],$query)!==false));
  $total=count($options);$pages=max(1,(int)ceil($total/$limit));
  return ['platform'=>$args['platform']??'all','effective_platform'=>$effectivePlatform==='windows'?'steam':($effectivePlatform==='mobile'?'android':'all'),'kind'=>$kind,'options'=>array_slice($options,($page-1)*$limit,$limit),'total_options'=>$total,'page'=>$page,'pages'=>$pages,'limit'=>$limit,'has_more'=>$page<$pages,'source'=>'saved catalog filter dictionary','note'=>$kind==='countries'?'Pass selected IDs in the countries array. Matches any selected country with an actual saved score; none means no country scores. All is the default. This is not country availability.':($kind==='engines'?'Engine filtering is supported for platform=steam.':'Use the exact id as the category argument.')];
 }
 if($name==='catalog_freshness'){
  mcp_discovery_check_keys($args,[]);$db=mcp_db();
  $control=$db->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1')->fetch();
  $latest=$db->query('SELECT id,state,created_at,completed_at FROM pipeline_cycles ORDER BY id DESC LIMIT 1')->fetch();$active=null;$stages=[];$index=null;
  if($control&&$control['active_cycle']!==null){$cycle=(int)$control['active_cycle'];$q=$db->prepare('SELECT id,state,created_at,completed_at FROM pipeline_cycles WHERE id=?');$q->execute([$cycle]);$active=$q->fetch()?:null;$q=$db->prepare('SELECT provider,scan_done,discovery_done,rankings_done FROM pipeline_stages WHERE cycle_id=? ORDER BY provider LIMIT 2');$q->execute([$cycle]);$stages=$q->fetchAll();$q=$db->prepare('SELECT state,captured_at,completed_at FROM pipeline_index_runs WHERE cycle_id=?');$q->execute([$cycle]);$index=$q->fetch()?:null;}
  foreach(['latest','active'] as $variable)if(is_array($$variable))foreach(['id','created_at','completed_at'] as $field)if(($$variable)[$field]!==null)($$variable)[$field]=(int)($$variable)[$field];
  foreach($stages as &$stage)foreach(['scan_done','discovery_done','rankings_done'] as $field)$stage[$field]=(bool)$stage[$field];unset($stage);
  if($index)foreach(['captured_at','completed_at'] as $field)if($index[$field]!==null)$index[$field]=(int)$index[$field];
  return ['observed_at'=>time(),'storage'=>'canonical_database','collection_paused'=>$control?(bool)$control['paused']:null,'active_cycle'=>$active,'latest_cycle'=>$latest?:null,'stages'=>$stages,'indexing'=>$index,'trends_enabled'=>false,'read_triggers_collection'=>false,'read_triggers_indexing'=>false,'timestamp_unit'=>'unix_seconds_utc','note'=>'Cycle completion is collection progress, not a guarantee that every external store returned fresh data. Use per-game source timestamps; absent values remain unknown.'];
 }
 throw new InvalidArgumentException('Unknown discovery tool.');
}

/** Bounded ID retrieval. Missing indexes fail closed; never fall back to a catalog scan. */
function mcp_discovery_candidate_ids(PDO $index,PDO $db,string $match):array {
 $index->exec('PRAGMA query_only=ON');
 if($index->query("SELECT v FROM state WHERE k='ready'")->fetchColumn()!=='1')throw new RuntimeException('Saved search index is not ready.');
 $q=$index->prepare('SELECT rowid FROM search_ids WHERE search_ids MATCH ? ORDER BY rowid LIMIT 1001');$q->execute([$match]);$indexed=$q->fetchAll(PDO::FETCH_COLUMN);
 $pending=$db->query('SELECT game_id FROM search_index_queue ORDER BY game_id LIMIT 1001')->fetchAll(PDO::FETCH_COLUMN);
 return ['ids'=>array_values(array_unique(array_map('intval',[...array_slice($indexed,0,1000),...array_slice($pending,0,1000)]))),'indexed_candidates'=>min(1000,count($indexed)),'pending_candidates'=>min(1000,count($pending)),'indexed_truncated'=>count($indexed)>1000,'pending_truncated'=>count($pending)>1000];
}

/** Canonical filter/sort builder over a finite saved-index pool, never the unbounded search reader. */
function mcp_discovery_bounded_search(array $params,int $pageSize=100,?string $excludePackage=null):array {
 $query=$params['q']??null;
 if(!is_string($query)||!preg_match('//u',$query)||preg_match('/[\p{Cc}\p{Cf}]/u',$query))throw new InvalidArgumentException('Search requires 3 to 200 literal characters.');
 $query=trim($query);$length=preg_match_all('/./us',$query);if($length<3||$length>200)throw new InvalidArgumentException('Search requires 3 to 200 literal characters; shorter queries cannot use the saved search index.');
 $page=mcp_discovery_int($params['page']??1,1,10000);mcp_discovery_int($pageSize,1,100);
 require_once mcp_home().'/catalog-migration/browse.php';
 $match=browse_search_match($query);if($match===null)throw new InvalidArgumentException('Query cannot use the saved search index.');
 $path=mcp_home().'/catalog-migration/search-index.sqlite3';if(!is_file($path))throw new RuntimeException('Saved search index is unavailable.');
 $index=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $pool=mcp_discovery_candidate_ids($index,mcp_db(),$match);$ids=$pool['ids'];unset($pool['ids']);$params['q']='';
 $result=v2_games($params,function(PDO $db,string $base,string $countBase,array $values,string $order,?array $collection)use($ids,$excludePackage,$query,$page,$pageSize,$params):array {
  if(!$ids)return ['games'=>[],'total'=>0,'page'=>$page,'pages'=>1,'page_size'=>$pageSize,'collection'=>$collection];
  // Global metric pagination hints are inappropriate for a small explicit candidate pool.
  $base=str_replace([' FORCE INDEX(most_rated) STRAIGHT_JOIN',' FORCE INDEX(most_installed) STRAIGHT_JOIN'],' JOIN',$base);
  $base=mcp_research_filter_sql($base,$values,$params['research_filters']??[]);
  $tail=(str_contains($base,' WHERE ')?' AND ':' WHERE ').'g.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';$bindings=[...$values,...$ids];
  if($excludePackage!==null){$tail.=' AND g.package<>?';$bindings[]=$excludePackage;}
  $tail.=' AND (g.title REGEXP BINARY ? OR g.package REGEXP BINARY ? OR g.developer REGEXP BINARY ?)';$pattern=v2_literal_search($query);array_push($bindings,$pattern,$pattern,$pattern);
  $extras='';$sort=$params['order']??'created';
  if(in_array($sort,['growth','new_growth'],true))$extras=',gr.daily_rate growth_per_day,gr.gained growth_installs,gr.days growth_days,gr.observed_at growth_checked_at,gr.previous_at growth_started_at,'.($sort==='new_growth'?7:30).' growth_window_days';
  elseif(in_array($sort,['steam_wishlists','steam_new','steam_sales'],true))$extras=',sr.position steam_rank';
  $q=$db->prepare('SELECT g.id'.$extras.$base.$tail.' ORDER BY '.$order.' LIMIT '.$pageSize.' OFFSET '.(($page-1)*$pageSize));$q->execute($bindings);$ranked=$q->fetchAll(PDO::FETCH_ASSOC);
  // Count only the finite candidate pool, never the full catalog.
  $q=$db->prepare('SELECT COUNT(*)'.$base.$tail);$q->execute($bindings);$matched=(int)$q->fetchColumn();$games=[];
  if($ranked){$q=$db->prepare('SELECT * FROM catalog_cards WHERE id IN ('.implode(',',array_fill(0,count($ranked),'?')).')');$q->execute(array_column($ranked,'id'));$by=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'id');foreach($ranked as $row){$game=array_merge($by[$row['id']],$row);$card=mcp_catalog_card($game);$fields=[];foreach(['title','package','developer'] as $field)if(preg_match('~'.$pattern.'~u',(string)($game[$field]??'')))$fields[]=$field;$card['match_basis']=['literal_query'=>$query,'matched_fields'=>$fields];$games[]=$card;}}
  return ['games'=>$games,'total'=>$matched,'page'=>$page,'pages'=>max(1,(int)ceil($matched/$pageSize)),'page_size'=>$pageSize,'collection'=>$collection];
 });
 $complete=!$pool['indexed_truncated']&&!$pool['pending_truncated'];
 return $result+['applied_filters'=>$params['research_filters']??new stdClass(),'total_scope'=>'retrieved_candidate_pool','coverage'=>$pool+['complete_for_saved_literal_query'=>$complete,'candidate_limit'=>2000,'ranking_scope'=>'Saved metrics within the retrieved candidate pool only.','filter_scope'=>'Platform, category, availability and dates filter the bounded global text candidate pool after retrieval.'],'scope_note'=>$complete?'All retrieved literal matches are represented by the pagination; saved data is not a fresh external-store check.':'Candidate retrieval reached a bound. Total and ranking apply only to this pool, not all catalog matches; narrow the query.'];
}
function mcp_discovery_competitors(array $args):array {
 mcp_discovery_check_keys($args,['package','query','platform','category','availability','sort','limit','countries']);
 $package=mcp_catalog_package($args['package']??null);$query=$args['query']??null;
 if(!is_string($query)||!preg_match('//u',$query)||preg_match('/[\p{Cc}\p{Cf}]/u',$query))throw new InvalidArgumentException('A literal search query of 3 to 80 characters is required.');
 $query=trim($query);$length=preg_match_all('/./us',$query);if($length<3||$length>80)throw new InvalidArgumentException('A literal search query of 3 to 80 characters is required.');
 $limit=mcp_discovery_int($args['limit']??20,1,50);$sort=$args['sort']??'rating_count_desc';if(!in_array($sort,['rating_count_desc','installs_desc','rating_desc','created'],true))throw new InvalidArgumentException('Invalid candidate ranking.');
 $anchor=mcp_catalog_row($package);$publicPlatform=$args['platform']??($anchor['platform']==='windows'?'steam':'android');$platform=mcp_discovery_platform($publicPlatform);
 $category=$args['category']??($anchor['category']??'game');if(!is_string($category)||$category==='')$category='game';
 $params=['countries'=>mcp_country_param($args['countries']??[]),'platform'=>$platform,'category'=>$category,'availability'=>$args['availability']??'all','order'=>$sort,'q'=>$query];
 $result=mcp_discovery_bounded_search($params,$limit,$package);
 return ['anchor'=>mcp_catalog_card($anchor),'criteria'=>['query'=>$query,'platform'=>$publicPlatform,'category'=>$category,'availability'=>$params['availability'],'sort'=>$sort],'candidates'=>$result['games'],'limit'=>$limit,'coverage'=>$result['coverage']+['matched_in_candidate_pool'=>$result['total'],'more_in_candidate_pool'=>$result['total']>$limit],'relevance_note'=>'Literal query matches in title, package or developer, with the stated filters. These are research candidates, not verified competitors or a semantic niche group. The anchor is excluded. Missing metrics remain unknown.','next_step'=>!$result['coverage']['complete_for_saved_literal_query']?'Narrow the literal query; category/platform filters refine this retrieved pool but do not recover omitted candidates. This is not a complete global top list.':($result['total']>$limit?'Increase limit up to 50 or narrow the query to examine remaining candidates.':'Use game_history and compare_games to investigate candidates.')];
}
