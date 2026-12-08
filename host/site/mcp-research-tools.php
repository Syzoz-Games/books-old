<?php
declare(strict_types=1);
/** Evidence-oriented tools. Exact-key reads or explicitly bounded samples only. */
require_once __DIR__.'/mcp-research-filters.php';
function mcp_research_tool_definitions():array {
 $package=['type'=>'string','maxLength'=>250];
 $packages=['type'=>'array','items'=>$package,'minItems'=>1,'maxItems'=>12,'uniqueItems'=>true];
 $platform=['type'=>'string','enum'=>['android','steam'],'default'=>'android'];
 $category=['type'=>'string','minLength'=>1,'maxLength'=>330];
 $days=['type'=>'integer','minimum'=>2,'maximum'=>90,'default'=>30];
 $limit=['type'=>'integer','minimum'=>1,'maximum'=>100,'default'=>25];
 $specs=[
  ['research_guide','Discover research workflows, example arguments, data coverage and limitations. Includes how to find most rated versus highest rated and filter saved numeric metrics.',[],[]],
  ['top_rated_games','Rank saved games by highest canonical score after a minimum rating-count threshold (default 1000). This is an evidence threshold, not a statistical confidence interval. Android and Steam are separate.',['platform'=>$platform,'category'=>$category,'min_rating_count'=>['type'=>'integer','minimum'=>1,'maximum'=>9007199254740991,'default'=>1000],'min_rating'=>['type'=>'number','minimum'=>0,'maximum'=>5,'default'=>0],'countries'=>mcp_country_schema(),'page'=>['type'=>'integer','minimum'=>1,'maximum'=>10000,'default'=>1]],[]],
  ['country_rankings','Rank Android games by an actual saved rating for one country, with its observation timestamp. US uses the newest valid canonical/regional evidence. This is not store availability, installs by country or rating-count ranking.',['country'=>['type'=>'string','minLength'=>2,'maxLength'=>2],'category'=>$category,'limit'=>$limit,'page'=>['type'=>'integer','minimum'=>1,'maximum'=>100,'default'=>1]],['country']],
  ['release_date_evidence','Explain the chosen release date, source and fallback dates, including AppStoreSpy check and regional-search progress. Third-party reported dates are not independently verified original worldwide launches.',['package'=>$package],['package']],
  ['collection_diagnostics','Explain saved collection evidence for one game: last successful metric timestamps, retained observation issue, preferred release-source retry and regional search progress. No worker credentials, raw logs or refreshes.',['package'=>$package],['package']],
  ['game_monetization','Read saved free/paid, advertised price, ads and IAP declarations with unknowns preserved. Price is display text, not a normalized amount. No revenue or actual ad-network use is inferred.',['package'=>$package],['package']],
  ['developer_overview','Summarize a developer anchored by one game. Samples up to 100 most-installed saved games with metrics coverage and release-date bases. Total catalog count is separate from sample statistics; names are not verified legal identities.',['package'=>$package],['package']],
  ['category_profile','Summarize up to 100 most-rated saved games in a category, with count coverage, score distributions and monetization. This deliberate popular-game sample is not an unbiased market census.',['platform'=>$platform,'category'=>$category],['category']],
  ['compare_categories','Compare up to four category profiles on one platform using the same most-rated sampling rule and explicit coverage. Sample medians do not estimate the whole market.',['platform'=>$platform,'categories'=>['type'=>'array','items'=>$category,'minItems'=>2,'maxItems'=>4,'uniqueItems'=>true]],['categories']],
  ['breakout_candidates','Inspect up to 100 leading saved seven-day Android growth candidates and compare their overlapping 30-day rate. Return positive short-versus-long differences with timestamps and sample coverage. Not a global acceleration ranking or a prediction.',['category'=>$category,'limit'=>$limit],[]],
  ['growth_acceleration','Compare actual observations in adjacent equal windows for one game. Suppress acceleration for corrections, source changes, sparse coverage or stale samples; intervals are observed averages.',['package'=>$package,'window_days'=>['type'=>'integer','minimum'=>3,'maximum'=>30,'default'=>7]],['package']],
  ['launch_cohort_report','Compare explicitly selected games by reported release date, age and saved current metrics. Separates fallback dates and unknowns. Current lifetime totals are not first-N-day launch performance.',['packages'=>$packages],['packages']],
  ['watchlist_report','Evaluate 1–12 explicit saved identities on demand: latest metrics, history summary and freshness diagnostics. Does not persist a watchlist, schedule checks or send notifications.',['packages'=>$packages,'days'=>$days,'stale_after_days'=>['type'=>'integer','minimum'=>1,'maximum'=>365,'default'=>7]],['packages']],
 ];
 return array_map(fn($s)=>['name'=>$s[0],'title'=>ucwords(str_replace('_',' ',$s[0])),'description'=>$s[1],'inputSchema'=>['type'=>'object','properties'=>$s[2]?:new stdClass(),'required'=>$s[3],'additionalProperties'=>false]],$specs);
}
function mcp_research_query(string $sql,array $values=[]):array {
 $q=mcp_db()->prepare($sql);$q->execute($values);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function mcp_research_call_tool(string $name,array $args):array {
 require_once mcp_home().'/catalog-migration/transactions.php';
 return v2_atomic(mcp_db(),fn()=>mcp_research_dispatch($name,$args));
}
function mcp_research_guide():array {
 $guide=file_get_contents(__DIR__.'/mcp-research-guide.txt');
 if($guide===false)throw new RuntimeException('Research reference unavailable');
 return ['reference_guide'=>$guide,'reference_version'=>'2026-12-08',
  'schema_authority'=>'Use the current MCP tools/list schemas; this guide explains semantics and does not replace live schemas.',
  'workflows'=>[
  ['task'=>'Most rated by count','tool'=>'search_games','arguments'=>['platform'=>'android','sort'=>'rating_count_desc']],
  ['task'=>'Highest score with substantial evidence','tool'=>'top_rated_games','arguments'=>['platform'=>'android','min_rating_count'=>10000]],
  ['task'=>'Free, ad-supported games with strong saved metrics','tool'=>'search_games','arguments'=>['platform'=>'android','sort'=>'rating_count_desc','is_free'=>true,'has_ads'=>true,'min_installs'=>100000,'min_rating'=>4,'min_rating_count'=>1000]],
  ['task'=>'Rating in a specific country','tool'=>'country_rankings','arguments'=>['country'=>'BR']],
  ['task'=>'Explain a release-date mismatch','tools'=>['release_date_evidence','collection_diagnostics']],
  ['task'=>'Investigate growth','tools'=>['breakout_candidates','growth_acceleration','game_history']],
  ['task'=>'Compare a market sample','tools'=>['filter_options','category_profile','compare_categories','developer_overview']],
  ['task'=>'Check chosen games','tools'=>['watchlist_report','launch_cohort_report','game_monetization']]],
  'search_filters'=>array_keys(mcp_research_filter_definitions()),'countries'=>'Saved numeric rating evidence only, not regional store availability. Use filter_options(kind=countries).',
  'release_dates'=>'A reported store/third-party date is distinguished from first build, catalog, update and first recorded fallbacks.',
  'unsupported'=>['Scheduled alerts and persistent watchlists','Historical Steam rank movement (only current snapshots saved)','Verified semantic similarity','Exact revenue, sales or wishlist counts'],
  'semantics'=>['Missing is unknown; recorded zero remains zero.','Sample statistics always disclose selection and coverage.','No tool refreshes stores, starts workflows or changes catalog records.']];
}
function mcp_research_dispatch(string $name,array $a):array {
 if($name==='research_guide')return mcp_research_guide();
 if($name==='top_rated_games'){
  $a['min_rating_count']=$a['min_rating_count']??1000;$a['min_rating']=$a['min_rating']??0;$a['platform']=$a['platform']??'android';$a['sort']='rating_desc';$a['availability']='live';
  $r=mcp_catalog_call_tool('search_games',$a);$r['ranking_note']='Highest canonical score among nonremoved saved games meeting the minimum count. Counts and scores can have different observation dates/scopes; this is not a statistical confidence score. Country filters require saved country coverage; use country_rankings to sort by that country score.';return $r;
 }
 if($name==='country_rankings')return mcp_research_country_rankings($a);
 if($name==='category_profile')return mcp_research_category($a['platform']??'android',$a['category']);
 if($name==='compare_categories')return ['platform'=>$a['platform']??'android','profiles'=>array_map(fn($c)=>mcp_research_category($a['platform']??'android',$c),$a['categories']),'note'=>'Each category uses its own most-rated sample; categories can overlap. Statistics describe the sample, not the total addressable market.'];
 if($name==='breakout_candidates')return mcp_research_breakouts($a);
 if($name==='launch_cohort_report'){
  $lookup=mcp_catalog_batch_lookup($a['packages']);$games=[];$now=time();
  foreach($lookup['results'] as $r){if($r['status']!=='found'){$games[]=$r;continue;}$g=$r['game'];$at=$g['release_ts']??null;$reported=($g['release_basis']??null)==='store';$games[]=['package'=>$g['package'],'status'=>'found','game'=>$g,'reported_release_date'=>$reported&&$at!==null?gmdate('Y-m-d',(int)$at):null,'age_days'=>$reported&&$at!==null&&$at<=$now?(int)floor(($now-$at)/86400):null,'cohort_eligible'=>$reported&&$at!==null&&$at<=$now,'exclusion_reason'=>!$reported?'release_is_fallback_or_unknown':($at===null?'release_missing':($at>$now?'future_release':null))];}
  return ['games'=>$games,'as_of'=>$now,'selection'=>'Explicit input identities; no automatic or unbiased cohort selection.','note'=>'Reported dates may come from third parties. These are current saved lifetime metrics, not measurements at equal days since launch. Use release_date_evidence to inspect provenance.'];
 }
 if($name==='watchlist_report'){
  $out=[];foreach($a['packages'] as $p){try{$h=mcp_analytics_history(mcp_catalog_package($p),$a['days']??30,'auto');$g=mcp_catalog_call_tool('game_details',['package'=>$p]);unset($g['description'],$g['description_note'],$g['description_truncated']);$out[]=['package'=>$p,'status'=>'found','game'=>$g,'metric'=>$h['metric'],'summary'=>$h['summary'],'diagnostics'=>mcp_analytics_diagnostics($g,$h,time(),$a['stale_after_days']??7)];}catch(InvalidArgumentException $e){$out[]=['package'=>$p,'status'=>'not_saved','error'=>$e->getMessage()];}}
  return ['results'=>$out,'checked_at'=>time(),'persisted'=>false,'notifications_sent'=>false,'note'=>'On-demand saved-data report. Android installs and Steam reviews are different metrics.'];
 }
 $p=mcp_catalog_package($a['package']??null);$g=mcp_catalog_row($p);$id=(int)$g['id'];
 if($name==='release_date_evidence')return mcp_research_release($g);
 if($name==='collection_diagnostics'){
  $provider=$g['platform']==='windows'?'steam':'google_play';
  $issue=mcp_research_query('SELECT code,cycle_id,first_seen,last_seen,attempts FROM pipeline_observation_issues WHERE provider=? AND game_id=?',[$provider,$id])[0]??null;
  $release=$g['platform']==='mobile'?mcp_research_release($g):null;
  return ['package'=>$p,'provider'=>$provider,'availability'=>$g['availability'],'timestamps'=>array_intersect_key($g,array_flip(['availability_checked_at','metrics_checked_at','rating_checked_at','installs_checked_at'])),'retained_issue'=>$issue,'issue_note'=>'A retained issue is a failed or incomplete observation, not proof of removal. Successful metric timestamps can be later than an issue. Missing issue does not prove every source succeeded.','release_checks'=>$release===null?null:['preferred_source_check'=>$release['preferred_source_check'],'regional_search'=>$release['regional_search']],'read_only'=>true];
 }
 if($name==='game_monetization'){
  $commerce=mcp_research_query('SELECT is_free,price,ads_supported,iap,iap_range FROM game_commerce WHERE game_id=?',[$id])[0]??[];
  foreach(['is_free','ads_supported','iap'] as $k)$commerce[$k]=isset($commerce[$k])?(bool)$commerce[$k]:null;
  return ['package'=>$p,'monetization'=>$commerce,'metrics_checked_at'=>$g['metrics_checked_at']??null,'note'=>'Saved provider declarations; no dedicated commerce timestamp is available. Price/IAP range are display text with their original currencies; do not sum or compare as normalized amounts. Unknown ads/IAP does not mean false. No revenue is inferred.'];
 }
 if($name==='developer_overview'){
  $r=mcp_catalog_call_tool('developer_games',['package'=>$p,'sort'=>'installs']);
  return ['developer'=>$r['developer'],'total_saved_games'=>$r['total'],'availability'=>$r['availability'],'sample'=>mcp_research_sample($r['games']),'selection'=>'First 100 games ordered by saved installs, including unknown and removed listings.','sample_complete'=>$r['total']<=count($r['games']),'examples'=>array_slice($r['games'],0,10),'identity_note'=>'Exact saved developer name on one platform; not verified corporate ownership. Install totals are not unique users and Steam ownership estimates are separate from Android installs.'];
 }
 if($name==='growth_acceleration'){
  $days=$a['window_days']??7;$h=mcp_analytics_history($p,$days*2,'auto');
  return ['package'=>$p,'metric'=>$h['metric'],'estimated'=>$h['estimated'],'analysis'=>mcp_research_acceleration($h['points'],$days,time()),'note'=>'Adjacent window interval averages from actual observations. No interpolation or prediction. Historical install-source changes are not recorded per sample.'];
 }
 throw new InvalidArgumentException('Unknown research tool.');
}
function mcp_research_release(array $g):array {
 $id=(int)$g['id'];$dates=mcp_research_query('SELECT release_ts,release_basis,store_release_ts,store_release_checked_at,first_build_ts,catalog_created_ts,first_seen_at FROM games WHERE id=?',[$id])[0];
 $source=null;$check=null;$regions=null;
 if($g['platform']==='mobile'){
  $source=mcp_research_query('SELECT source FROM play_release_sources WHERE game_id=?',[$id])[0]['source']??null;
  $check=mcp_research_query('SELECT state,reason,checked_at,retry_after_cycle,attempts FROM play_appstorespy_checks WHERE game_id=?',[$id])[0]??null;
  $regions=mcp_research_query('SELECT region_version,next_region,completed_at,last_checked_at,retry_after_cycle FROM play_release_search WHERE game_id=?',[$id])[0]??null;
 }
 $at=$dates['release_ts'];$reported=$dates['release_basis']==='store';
 return ['package'=>$g['package'],'chosen_date'=>$at===null?null:gmdate('Y-m-d',(int)$at),'basis'=>$dates['release_basis'],'is_reported_release'=>$reported,'source_provenance_saved'=>$source!==null||$g['platform']==='windows','reported_source'=>$reported?($source??($g['platform']==='windows'?'steam':'google_play')):null,'source_url'=>$source==='appstorespy'?'https://appstorespy.com/android-google-play/'.rawurlencode($g['package']).'-trends-revenue-statistics-downloads-ratings':mcp_catalog_card($g)['store_url'],'saved_dates'=>$dates,'preferred_source_check'=>$check,'regional_search'=>$regions,'note'=>'Store/third-party reported release dates are not independently verified original worldwide launches. When source_provenance_saved is false, the store source is inferred from platform. Update, first-build, catalog and first-recorded dates are fallbacks. A pending retry keeps existing values; completed regional search does not mean the preferred source succeeded.'];
}
function mcp_research_sample(array $games):array {
 $out=['games'=>count($games),'metrics'=>[],'monetization'=>[],'release_bases'=>[],'availability'=>[]];
 foreach(['installs','rating','rating_count'] as $key){$v=[];foreach($games as $g)if(isset($g[$key]))$v[]=(float)$g[$key];sort($v,SORT_NUMERIC);$n=count($v);$out['metrics'][$key]=['known'=>$n,'unknown'=>count($games)-$n,'median'=>$n?($v[intdiv($n-1,2)]+$v[intdiv($n,2)])/2:null,'minimum'=>$n?$v[0]:null,'maximum'=>$n?$v[$n-1]:null];}
 foreach(['is_free','ads_supported','iap'] as $key){$counts=['yes'=>0,'no'=>0,'unknown'=>0];foreach($games as $g)$counts[!isset($g[$key])?'unknown':((bool)$g[$key]?'yes':'no')]++;$out['monetization'][$key]=$counts;}
 foreach($games as $g){foreach(['release_basis'=>'release_bases','availability'=>'availability'] as $key=>$target){$v=$g[$key]??'unknown';$out[$target][$v]=($out[$target][$v]??0)+1;}}
 return $out;
}
function mcp_research_category(string $platform,string $category):array {
 if($category==='game'||$category==='steam')throw new InvalidArgumentException('Choose a specific category ID from filter_options.');
 $r=mcp_catalog_call_tool('search_games',['platform'=>$platform,'category'=>$category,'sort'=>'rating_count_desc','availability'=>'live']);
 return ['platform'=>$platform,'category'=>$category,'total_matching_saved_games'=>$r['total'],'sample'=>mcp_research_sample($r['games']),'sample_complete'=>$r['total']<=count($r['games']),'selection'=>'Up to 100 most-rated nonremoved games in this saved category; popular-game selection bias.','examples'=>array_slice($r['games'],0,5),'note'=>'Medians describe this sample, not the whole category or all stores. Nonremoved includes unknown availability. Release bases distinguish real reported dates from fallbacks.'];
}
function mcp_research_breakouts(array $a):array {
 $r=mcp_catalog_call_tool('search_games',['platform'=>'android','sort'=>'new_growth','availability'=>'live','category'=>$a['category']??'game']);$games=$r['games'];$long=[];
 if($games){$q=mcp_research_query('SELECT g.package,r.daily_rate,r.days,r.previous_at,r.observed_at FROM games g JOIN growth_rates r ON r.game_id=g.id AND r.window_days=30 WHERE g.package IN ('.implode(',',array_fill(0,count($games),'?')).')',array_column($games,'package'));$long=array_column($q,null,'package');}
 $out=[];$now=time();foreach($games as $g){$l=$long[$g['package']]??null;$short=$g['growth_per_day']??null;if(!$l||$short===null||$l['daily_rate']===null||$l['daily_rate']<=0||$short<=$l['daily_rate']||($g['growth_days']??0)<3||$l['days']<14||abs(($g['growth_checked_at']??0)-$l['observed_at'])>86400||$now-($g['growth_checked_at']??0)>3*86400||$g['growth_checked_at']>$now||$l['observed_at']>$now)continue;$out[]=['game'=>$g,'long_window'=>$l,'short_vs_long_ratio'=>round($short/$l['daily_rate'],4),'daily_rate_difference'=>round($short-$l['daily_rate'],4)];}
 usort($out,fn($x,$y)=>($y['short_vs_long_ratio']<=>$x['short_vs_long_ratio'])?:strcmp($x['game']['package'],$y['game']['package']));
 return ['candidates'=>array_slice($out,0,$a['limit']??25),'qualifying_in_sample'=>count($out),'sampled_games'=>count($games),'total_growth_candidates'=>$r['total'],'sample_complete'=>$r['total']<=count($games),'selection'=>'First 100 saved seven-day growth leaders, reranked within this sample by short/long ratio. Requires 3/14 observed days, positive long rate and aligned endpoints within one day; latest short sample at most three days old.','note'=>'Windows overlap; this ratio is not adjacent-period acceleration. Use growth_acceleration and game_history to investigate. Missing or sparse history is excluded, not zero.'];
}
function mcp_research_acceleration(array $points,int $days,int $now):array {
 $split=$now-$days*86400;$first=[];$second=[];
 foreach($points as $p){$at=$p['observed_at'];if($at<$now-2*$days*86400||$at>$now)continue;$s=['observed_at'=>$at,'total'=>$p['total'],'source'=>$p['source']??null,'period'=>$p['period']??1];if($at<=$split)$first[]=$s;if($at>=$split)$second[]=$s;}
 $old=mcp_analytics_summarize($first,$days,$split)['summary'];$new=mcp_analytics_summarize($second,$days,$now)['summary'];$reasons=[];
 foreach(['previous'=>$old,'recent'=>$new] as $k=>$s){if($s['observations']<2||($s['observed_days']??0)<$days*.6)$reasons[]=$k.'_insufficient_coverage';if($s['contains_decrease']||$s['contains_source_change'])$reasons[]=$k.'_correction_or_source_change';if(($s['largest_interval_days']??0)>3)$reasons[]=$k.'_sparse_intervals';}
 if($first&&$second){$left=end($first);$right=$second[0];if($right['total']<$left['total']||$right['source']!==$left['source'])$reasons[]='boundary_correction_or_source_change';}
 if($new['last_observation_at']===null||$now-$new['last_observation_at']>3*86400)$reasons[]='recent_observation_stale';
 $ok=!$reasons;$a=$old['average_daily_change'];$b=$new['average_daily_change'];
 return ['window_days'=>$days,'previous'=>$old,'recent'=>$new,'comparable'=>$ok,'unavailable_reasons'=>$reasons,'daily_rate_change'=>$ok?$b-$a:null,'rate_ratio'=>$ok&&$a>0?round($b/$a,4):null,'ratio_note'=>$ok&&$a===0.0?'Previous rate is zero; a ratio is undefined.':null];
}
function mcp_research_country_rankings(array $a):array {
 $country=$a['country'];if(!preg_match('/^[A-Z]{2}$/D',$country))throw new InvalidArgumentException('Use an uppercase country code from filter_options.');
 $known=mcp_research_query('SELECT code,name FROM rating_markets WHERE code=?',[$country]);if(!$known)throw new InvalidArgumentException('Unknown rating country.');
 // Reuse the same US precedence rules as country-filter.php. No country count is invented.
 $regional="SELECT cr.game_id,cr.rating,cr.checked_at FROM game_market_ratings cr WHERE cr.market_code=? AND cr.status='ok' AND cr.rating BETWEEN 1 AND 5 AND cr.checked_at>0";$values=[$country];
 if($country==='US'){
  $regional.=" AND NOT EXISTS (SELECT 1 FROM game_metrics cm WHERE cm.game_id=cr.game_id AND cm.rating_source='google_play' AND cm.rating_scope='US' AND cm.rating_checked_at>cr.checked_at AND (cm.rating BETWEEN 1 AND 5 OR (cm.rating IS NULL AND cm.rating_count=0)))";
  $regional.=" UNION ALL SELECT cm.game_id,cm.rating,cm.rating_checked_at FROM game_metrics cm WHERE cm.rating_source='google_play' AND cm.rating_scope='US' AND cm.rating BETWEEN 1 AND 5 AND cm.rating_checked_at>0 AND NOT EXISTS (SELECT 1 FROM game_market_ratings cr WHERE cr.game_id=cm.game_id AND cr.market_code='US' AND cr.checked_at>=cm.rating_checked_at AND cr.status IN ('ok','not_rated'))";
 }
 $where=" WHERE g.platform='mobile' AND g.availability<>'removed'";
 if(isset($a['category'])&&$a['category']!=='game'){$where.=' AND g.category=?';$values[]=$a['category'];}
 $limit=$a['limit']??25;$page=$a['page']??1;
 $rows=mcp_research_query('SELECT g.id,cs.rating country_rating,cs.checked_at country_rating_checked_at FROM ('.$regional.') cs JOIN games g ON g.id=cs.game_id'.$where.' ORDER BY cs.rating DESC,g.id LIMIT '.($limit+1).' OFFSET '.(($page-1)*$limit),$values);
 $more=count($rows)>$limit;$rows=array_slice($rows,0,$limit);$cards=mcp_research_cards(mcp_db(),$rows);
 // Cards intentionally project only canonical fields; attach separately named country evidence.
 foreach($cards as $i=>&$card){$card['country_rating']=(float)$rows[$i]['country_rating'];$card['country_rating_checked_at']=(int)$rows[$i]['country_rating_checked_at'];$card['country_rating_count']=null;}unset($card);
 return ['country'=>$known[0],'games'=>$cards,'page'=>$page,'limit'=>$limit,'has_more'=>$more,'next_page'=>$more&&$page<100?$page+1:null,'pagination_capped'=>$more&&$page===100,'note'=>'Ranked by saved country score; ties use stable game ID. Country-specific rating counts are not saved. Canonical rating_count is separate and must not be used as the country count. Nonremoved includes unknown availability.'];
}
