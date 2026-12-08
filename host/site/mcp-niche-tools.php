<?php
declare(strict_types=1);
/** Browse saved website niche families without rebuilding their index. */
function mcp_niche_tool_definitions():array {
 $search=mcp_catalog_tool_definitions();$properties=[];foreach($search as $tool)if($tool['name']==='search_games')$properties=$tool['inputSchema']['properties'];
 $allowed=['platform','query','sort','availability','category','engine','countries','released_from','released_to','page'];$properties=array_intersect_key($properties,array_flip($allowed));
 $description='Browse the website Group by niche across all matching saved games. Returns 24 groups per page, matching game counts and up to six previews per group. Order follows the first matching game in the requested sort, not group size. Singleton groups are included. Saved families are research hints, not verified clones, market saturation or predictions. Does not rebuild the index.';
 $members=$properties;$members['group_id']=['type'=>'string','minLength'=>1,'maxLength'=>250,'description'=>'Exact id returned by niche_groups; reuse the same filters.'];
 return [
 ['name'=>'niche_profile','description'=>'Count a complete saved niche family by Android/Steam and live/removed state. Includes known reported release dates, last 7/30/90-day reported launches, fallback/unknown dates and distinct saved developer labels. Uses exact saved group membership, not keyword matches or a preview sample. Not a store-wide clone census; no gameplay verification or growth prediction.','inputSchema'=>['type'=>'object','properties'=>['group_id'=>$members['group_id'],'platform'=>['type'=>'string','enum'=>['all','android','steam']],'availability'=>['type'=>'string','enum'=>['all','live','removed']]],'required'=>['group_id']]],
 ['name'=>'niche_groups','description'=>$description,'inputSchema'=>['type'=>'object','properties'=>$properties]],
 ['name'=>'niche_group_games','description'=>'Read up to 100 matching games per page from one saved website niche group. Reuse the filters from niche_groups. Membership is saved grouping evidence, not proof of identical gameplay or clones.','inputSchema'=>['type'=>'object','properties'=>$members,'required'=>['group_id']]]
 ];
}
function mcp_niche_call_tool(string $name,array $a):array {
 if($name==='niche_profile')return mcp_niche_profile($a);
 require_once mcp_home().'/catalog-migration/niche-read.php';
 $params=['countries'=>mcp_country_param($a['countries']??[]),'platform'=>mcp_catalog_platform($a['platform']??'all'),'q'=>$a['query']??'','order'=>$a['sort']??'created','availability'=>$a['availability']??'all','category'=>$a['category']??'game','engine'=>$a['engine']??'','from'=>$a['released_from']??'','to'=>$a['released_to']??''];
 if(strlen($params['q'])>200)throw new InvalidArgumentException('Query exceeds 200 UTF-8 bytes.');
 $group=$name==='niche_group_games'?($a['group_id']??''):'';
 if($name==='niche_group_games'&&$group==='')throw new InvalidArgumentException('Group id required.');
 $result=v2_atomic(mcp_db(),fn()=>v2_niche_results($params,$group,mcp_catalog_page($a['page']??1)));
 if(isset($result['groups']))foreach($result['groups'] as &$g)$g['preview']=array_map('mcp_catalog_card',$g['preview']);unset($g);
 if(isset($result['games'])&&is_array($result['games']))$result['games']=array_map('mcp_catalog_card',$result['games']);
 $result['page_size']=$group===''?24:100;
 $result['applied_filters']=$a;
 $result['scope_note']='Counts cover matching saved catalog records only. Saved niche membership does not establish clone identity, store-wide competition, organic demand or future virality.';
 return $result;
}

function mcp_niche_profile(array $a):array {
 $db=mcp_db();$group=$a['group_id']??'';$platform=mcp_catalog_platform($a['platform']??'all');$availability=$a['availability']??'all';
 if(!is_string($group)||strlen($group)>250||!in_array($availability,['all','live','removed'],true))throw new InvalidArgumentException('Invalid niche profile arguments.');
 require_once mcp_home().'/catalog-migration/transactions.php';
 return v2_atomic($db,function()use($db,$group,$platform,$availability){
  $index=$db->query("SELECT ready,source_generation FROM catalog_index_state WHERE name='niches'")->fetch(PDO::FETCH_ASSOC);if(!$index||!(int)$index['ready'])throw new RuntimeException('Niche index unavailable');
  $args=[];$where=[];$name=null;$singleton=false;
  if(preg_match('/^[a-f0-9]{20}$/D',$group)){
   $q=$db->prepare('SELECT id,name FROM niche_families WHERE source_id=UNHEX(?)');$q->execute([$group]);$family=$q->fetch(PDO::FETCH_ASSOC);if(!$family)throw new InvalidArgumentException('Saved niche group not found.');
   $name=$family['name'];$from=' FROM niche_members nm JOIN games g ON g.id=nm.game_id';$where[]='nm.family_id=?';$args[]=(int)$family['id'];
  }elseif(str_starts_with($group,'single:')){
   $package=mcp_catalog_package(substr($group,7));$q=$db->prepare('SELECT title FROM games g WHERE package=? AND NOT EXISTS(SELECT 1 FROM niche_members nm WHERE nm.game_id=g.id)');$q->execute([$package]);$name=$q->fetchColumn();if($name===false)throw new InvalidArgumentException('Singleton missing or assigned to a niche; refresh niche_groups.');
   $singleton=true;$from=' FROM games g';$where[]='g.package=?';$args[]=$package;
  }else throw new InvalidArgumentException('Invalid niche group id.');
  if($platform!=='all'){$where[]='g.platform=?';$args[]=$platform;}
  if($availability!=='all'){$where[]='g.availability=?';$args[]=$availability;}
  $now=time();$cut7=$now-7*86400;$cut30=$now-30*86400;$cut90=$now-90*86400;
  $sql="SELECT g.platform,g.availability,COUNT(*) games,COUNT(DISTINCT NULLIF(TRIM(g.developer),'')) developer_labels,
   SUM(g.release_basis='store' AND g.release_ts IS NOT NULL AND g.release_ts>0) reported_release_dates,
   SUM(CASE WHEN g.release_basis='store' AND g.release_ts BETWEEN $cut7 AND $now THEN 1 ELSE 0 END) reported_launches_7d,
   SUM(CASE WHEN g.release_basis='store' AND g.release_ts BETWEEN $cut30 AND $now THEN 1 ELSE 0 END) reported_launches_30d,
   SUM(CASE WHEN g.release_basis='store' AND g.release_ts BETWEEN $cut90 AND $now THEN 1 ELSE 0 END) reported_launches_90d,
   SUM(CASE WHEN g.release_basis<>'store' AND g.release_ts>0 THEN 1 ELSE 0 END) fallback_dates,
   SUM(CASE WHEN g.release_ts IS NULL OR g.release_ts<=0 THEN 1 ELSE 0 END) missing_dates".$from.' WHERE '.implode(' AND ',$where).' GROUP BY g.platform,g.availability ORDER BY g.platform,g.availability';
  $q=$db->prepare($sql);$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$total=0;
  foreach($rows as &$r){$r['platform']=$r['platform']==='windows'?'steam':'android';foreach($r as $key=>$v)if(!in_array($key,['platform','availability'],true))$r[$key]=(int)$v;$total+=$r['games'];}unset($r);
  return ['group_id'=>$group,'name'=>$name,'singleton'=>$singleton,'total_games'=>$total,'breakdown'=>$rows,'applied_filters'=>['platform'=>$platform==='windows'?'steam':($platform==='mobile'?'android':'all'),'availability'=>$availability], 'observed_at'=>$now,'index_generation'=>$index['source_generation'],'coverage'=>'complete_saved_group_membership_for_applied_filters','notes'=>['A saved family is not independently verified gameplay similarity or a complete store-wide competitor list.','Reported launch windows overlap and exclude fallback/unknown dates; provider dates may still be incorrect.','Developer labels are saved names, not verified independent companies. Counts are distinct within each breakdown row only.','No date/category/text filters are inherited from the discovery call. This profile counts the whole saved family subject only to platform and availability.','Small groups can reflect missing catalog data or incomplete grouping, not necessarily low competition.']];
 });
}
