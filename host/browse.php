<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/search.php';
require_once __DIR__.'/filter-options.php';
require_once __DIR__.'/transactions.php';
require_once __DIR__.'/country-filter.php';
require_once __DIR__.'/metric-page.php';require_once __DIR__.'/title-page.php';require_once __DIR__.'/rating-page.php';
/** Shadow backend only. No production routing until parity and freshness checks pass. */
function v2_query(string $sql,array $args=[]):PDOStatement{$q=catalog_v2_db()->prepare($sql);$q->execute($args);return $q;}
function v2_games(array $r,?Closure $resultQuery=null):array{
 return v2_atomic(catalog_v2_db(),fn()=>v2_games_query($r,$resultQuery));
}
function v2_games_query(array $r,?Closure $resultQuery=null):array{
 foreach(['availability','platform','order','category','engine','q','from','to'] as $field)if(isset($r[$field])&&!is_string($r[$field]))throw new InvalidArgumentException('Invalid '.$field.' filter');
 if(isset($r['page'])&&(!is_scalar($r['page'])||!preg_match('/^[0-9]{1,9}$/D',(string)$r['page'])))throw new InvalidArgumentException('Invalid page');
 $allowed=['all','live','removed'];$availability=$r['availability']??'all';if(!is_string($availability)||!in_array($availability,$allowed,true))throw new InvalidArgumentException('Invalid availability');
 $platform=v2_platform($r['platform']??'all');
 $countries=v2_country_filter($r['countries']??'');
 $orders=['created'=>'g.release_ts DESC,g.id DESC','oldest'=>'g.release_ts IS NULL,g.release_ts,g.package','upcoming'=>'g.release_ts IS NULL,g.release_ts,g.package','all'=>'g.title,g.package','title'=>'g.title,g.package','title_desc'=>'g.title DESC,g.package','installs_desc'=>'m.installs DESC,g.package','installs_asc'=>'m.installs IS NULL,m.installs,g.package','rating_count_desc'=>'m.rating_count DESC,g.package','rating_desc'=>'m.rating IS NULL,m.rating DESC,m.installs IS NULL,m.installs DESC,g.package','rating_asc'=>'m.rating IS NULL,m.rating,m.installs IS NULL,m.installs DESC,g.package','top_free'=>'m.installs IS NULL,m.installs DESC,g.release_ts IS NULL,g.release_ts DESC,g.package','top_paid'=>'m.installs IS NULL,m.installs DESC,g.release_ts IS NULL,g.release_ts DESC,g.package','new_free'=>'m.installs IS NULL,m.installs DESC,g.release_ts DESC,g.package','new_paid'=>'m.installs IS NULL,m.installs DESC,g.release_ts DESC,g.package'];
 $rankLists=['steam_wishlists'=>'popularwishlistfile','steam_new'=>'popularnewrelisesfile','steam_sales'=>'popularetopsellerfile'];
 foreach($rankLists as $name=>$list)$orders[$name]='sr.position,g.id';$orders['growth']=$orders['new_growth']='gr.daily_rate DESC,gr.game_id DESC';
 $order=$r['order']??'created';if(!is_string($order)||!isset($orders[$order]))throw new InvalidArgumentException('Sort not yet implemented in shadow backend');
 $w=[];$a=[];$collection=null;$now=time();$extraJoin='';$extras=[];
 if(isset($rankLists[$order])){if($platform!=='windows')throw new InvalidArgumentException('Steam rankings require Windows');$list=$rankLists[$order];$extraJoin=" JOIN store_rankings sr ON sr.game_id=g.id AND sr.list='".$list."'";$extras=['sr.position steam_rank'];$collection=['ranked_by'=>$order,'snapshot'=>(int)v2_query('SELECT MAX(snapshot_at) FROM store_rankings WHERE list=?',[$list])->fetchColumn(),'region'=>'US','label'=>['steam_wishlists'=>'Steam wishlist position','steam_new'=>'Top releases · release-date order','steam_sales'=>'Steam global top sellers'][$order]];}
 if(in_array($order,['growth','new_growth'],true)){if($platform==='windows')throw new InvalidArgumentException('Install growth is available for Mobile');$window=$order==='new_growth'?7:30;$extraJoin=' JOIN growth_rates gr ON gr.game_id=g.id AND gr.window_days='.$window;$w[]="gr.daily_rate>0 AND g.is_upcoming=0 AND g.platform='mobile'";$extras=['gr.daily_rate growth_per_day','gr.gained growth_installs','gr.days growth_days','gr.observed_at growth_checked_at','gr.previous_at growth_started_at',$window.' growth_window_days'];$collection=['ranked_by'=>'install_growth','window_days'=>$window,'label'=>'Estimated daily install growth · last '.$window.' days · available history'];}
 if($platform!=='all'){$w[]='g.platform=?';$a[]=$platform;}
 if($countries)$w[]=v2_country_condition($countries,$a);
 if($availability!=='all')$w[]=$availability==='removed'?"g.availability='removed'":"g.availability<>'removed'";
 if(in_array($order,['created','oldest'],true)){$w[]='g.is_upcoming=0 AND (g.release_ts IS NULL OR g.release_ts<=?)';$a[]=$now;}
 if($order==='upcoming'){$w[]='(g.is_upcoming=1 OR g.release_ts>?)';$a[]=$now;}
 if(in_array($order,['top_free','top_paid','new_free','new_paid'],true)){$free=in_array($order,['top_free','new_free'],true);$w[]='c.is_free=?';$a[]=(int)$free;$new=str_starts_with($order,'new_');if($new){$w[]='g.release_ts BETWEEN ? AND ?';array_push($a,$now-30*86400,$now);}$collection=['ranked_by'=>'installs','window_days'=>$new?30:null,'pricing'=>$free?'free':'paid'];}
 $cat=$r['category']??'game';if(!is_string($cat)||strlen($cat)>330)throw new InvalidArgumentException('Invalid category');if($cat==='steam')$w[]="g.platform='windows'";elseif(str_starts_with($cat,'steam_tag:')){$tag=substr($cat,10);if(!preg_match('/^.{1,80}$/usD',$tag)||preg_match('/[\p{Cc}\p{Cf}]/u',$tag))throw new InvalidArgumentException('Invalid tag');$w[]="g.id IN (SELECT gf.game_id FROM game_facets gf JOIN facets f ON f.id=gf.facet_id WHERE f.kind='tag' AND f.label=?)";$a[]=$tag;}elseif($cat!=='game'){$w[]='g.category=?';$a[]=$cat;}
 $search=$r['q']??'';if(!is_string($search)||strlen($search)>200||!preg_match('//u',$search))throw new InvalidArgumentException('Invalid search');$search=trim($search);if($search!==''){$pattern=v2_literal_search($search);$w[]="(g.title REGEXP BINARY ? OR g.package REGEXP BINARY ? OR g.developer REGEXP BINARY ?)";array_push($a,$pattern,$pattern,$pattern);if(v2_search_candidates($search))$w[]='g.id IN (SELECT game_id FROM search_candidates)';}
 if(!empty($r['engine'])){if($platform!=='windows'||!is_string($r['engine'])||strlen($r['engine'])>320)throw new InvalidArgumentException('Invalid engine');$w[]="g.id IN (SELECT gf.game_id FROM game_facets gf JOIN facets f ON f.id=gf.facet_id WHERE f.kind='engine' AND f.label=? COLLATE utf8mb4_general_ci)";$a[]=$r['engine'];}
 foreach(['from','to'] as $k){$date=$r[$k]??'';if($date==='')continue;if(!is_string($date)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$parts)||!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]))throw new InvalidArgumentException('Invalid date');$w[]='g.release_ts'.($k==='from'?'>=':'<').'?';$a[]=strtotime($date.'T00:00:00Z')+($k==='to'?86400:0);}
 if(($r['from']??'')!==''&&($r['to']??'')!==''&&$r['from']>$r['to'])throw new InvalidArgumentException('Invalid range');
 $pricing=in_array($order,['top_free','top_paid','new_free','new_paid'],true);
 $whereSql=$w?' WHERE '.implode(' AND ',$w):'';
 $countBase=' FROM games g'.($pricing?' JOIN game_commerce c ON c.game_id=g.id':'').$extraJoin.$whereSql;
 $metricIndex=['rating_count_desc'=>'most_rated','installs_desc'=>'most_installed','top_free'=>'most_installed','top_paid'=>'most_installed'][$order]??null;
 if($pricing&&($platform!=='mobile'||$availability!=='all'))$metricIndex=null;
 $ratingIndex=$resultQuery===null&&in_array($order,['rating_asc','rating_desc'],true);
 // Selective filters should sort their candidates instead of walking the global metric index.
 $selective=($countries&&!in_array('none',$countries,true))||$search!==''||$cat!=='game'||($r['engine']??'')!==''||($r['from']??'')!==''||($r['to']??'')!=='';
 if($selective){$metricIndex=null;$ratingIndex=false;}
 // Test pricing before primary-key game lookups; most imported rows have unknown prices.
 // Keep selective/date/availability counts on their existing game indexes.
 if(!$selective&&$platform==='mobile'&&$availability==='all'&&in_array($order,['top_free','top_paid'],true))$countBase=' FROM game_commerce c STRAIGHT_JOIN games g ON g.id=c.game_id'.$whereSql;
 $base=(($metricIndex||$ratingIndex)?' FROM game_metrics m FORCE INDEX('.($metricIndex??'highest_rating').') STRAIGHT_JOIN games g ON g.id=m.game_id':' FROM games g'.(str_contains($orders[$order],'m.')?' JOIN game_metrics m ON m.game_id=g.id':'')).($pricing?' JOIN game_commerce c ON c.game_id=g.id':'').$extraJoin.$whereSql;
 if($resultQuery)return $resultQuery(catalog_v2_db(),$base,$countBase,$a,$orders[$order],$collection);
 $total=(int)v2_query('SELECT COUNT(*)'.$countBase,$a)->fetchColumn();$pages=max(1,(int)ceil($total/100));$page=min($pages,max(1,(int)($r['page']??1)));
 $titleIndex=(!$countries||in_array('none',$countries,true))&&in_array($order,['all','title','title_desc'],true)&&in_array($platform,['all','mobile','windows'],true)&&$search===''&&$cat==='game'&&($r['engine']??'')===''&&($r['from']??'')===''&&($r['to']??'')==='';
 $ranked=$total===0?[]:($titleIndex?v2_title_page($platform,($page-1)*100,$order==='title_desc',$availability,$countries):($ratingIndex?v2_rating_page($base,$a,$order==='rating_desc',($page-1)*100):($metricIndex?v2_metric_page($base,$a,$order==='rating_count_desc'?'rating_count':'installs',($page-1)*100,100,$pricing?'g.release_ts IS NULL,g.release_ts DESC,g.package':'g.package'):v2_query('SELECT g.id'.($extras?','.implode(',',$extras):'').$base.' ORDER BY '.$orders[$order].' LIMIT 100 OFFSET '.(($page-1)*100),$a)->fetchAll())));$ids=array_column($ranked,'id');$extraBy=array_column($ranked,null,'id');$games=[];
 if($ids){$rows=v2_query('SELECT * FROM catalog_cards WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids)->fetchAll();$map=array_column($rows,null,'id');foreach($ids as $id)$games[]=array_merge($map[$id],$extraBy[$id]);}
 return ['games'=>$games,'total'=>$total,'page'=>$page,'pages'=>$pages,'page_size'=>100,'collection'=>$collection];
}
