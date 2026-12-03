<?php
declare(strict_types=1);
$fixture=sys_get_temp_dir().'/mcp-discovery-'.getmypid();mkdir($fixture,0700);mkdir($fixture.'/catalog-migration',0700);
file_put_contents($fixture.'/catalog-migration/filter-options.php','<?php function v2_categories($p){return [["id"=>"game","title"=>"All games"],["id"=>"game_action","title"=>"Action"],["id"=>"steam_tag:Action","title"=>"Action"]];} function v2_engines($p){return $p==="windows"?["Unity","Unreal"]:[];}');
function mcp_home():string {return $GLOBALS['fixture'];}
function mcp_db():PDO {return $GLOBALS['db'];}
function mcp_catalog_call_tool(string $name,array $args):array{return ['called'=>$name,'args'=>$args,'games'=>[]];}
require __DIR__.'/site/mcp-discovery-tools.php';
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function invalid(callable $fn):void {try{$fn();}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Expected input rejection');}
try {
 $defs=mcp_discovery_tool_definitions();check(count($defs)===4,'definitions');
 $r=mcp_discovery_call_tool('trend_candidates',[]);check($r['args']['platform']==='android'&&$r['args']['sort']==='new_growth','Android mapping');
 $r=mcp_discovery_call_tool('trend_candidates',['platform'=>'steam','days'=>30]);check($r['args']['sort']==='steam_sales'&&str_contains($r['scope_note'],'not represent historical'),'Steam meaning');
 invalid(fn()=>mcp_discovery_call_tool('trend_candidates',['days'=>8]));invalid(fn()=>mcp_discovery_call_tool('filter_options',['limit'=>101]));invalid(fn()=>mcp_discovery_call_tool('filter_options',['page'=>'1']));invalid(fn()=>mcp_discovery_call_tool('catalog_freshness',['debug'=>true]));
 $r=mcp_discovery_call_tool('filter_options',['query'=>'Action','limit'=>1,'page'=>2]);check(count($r['options'])===1&&$r['options'][0]['id']==='steam_tag:Action'&&$r['total_options']===2&&!$r['has_more'],'filter pagination');
 $r=mcp_discovery_call_tool('filter_options',['platform'=>'android','kind'=>'engines']);check($r['options']===[],'mobile engines');
 $r=mcp_discovery_call_tool('filter_options',['kind'=>'engines']);check(count($r['options'])===2&&$r['effective_platform']==='steam','default engines use Steam');
 $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $db->exec('CREATE TABLE pipeline_control(id INTEGER,active_cycle INTEGER,paused INTEGER);CREATE TABLE pipeline_cycles(id INTEGER,state TEXT,created_at INTEGER,completed_at INTEGER);CREATE TABLE pipeline_stages(cycle_id INTEGER,provider TEXT,scan_done INTEGER,discovery_done INTEGER,rankings_done INTEGER);CREATE TABLE pipeline_index_runs(cycle_id INTEGER,state TEXT,captured_at INTEGER,completed_at INTEGER);INSERT INTO pipeline_control VALUES(1,7,1);INSERT INTO pipeline_cycles VALUES(7,"index",100,NULL);INSERT INTO pipeline_stages VALUES(7,"google_play",1,1,0),(7,"steam",1,1,1);INSERT INTO pipeline_index_runs VALUES(7,"pending",200,NULL);');
 $index=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$index->exec("CREATE TABLE state(k TEXT,v TEXT);INSERT INTO state VALUES('ready','1');CREATE VIRTUAL TABLE search_ids USING fts5(title)");$put=$index->prepare('INSERT INTO search_ids(rowid,title) VALUES(?,?)');for($i=1;$i<=1001;$i++)$put->execute([$i,'bike']);$db->exec('CREATE TABLE search_index_queue(game_id INTEGER PRIMARY KEY)');$put=$db->prepare('INSERT INTO search_index_queue VALUES(?)');for($i=2001;$i<=3001;$i++)$put->execute([$i]);$pool=mcp_discovery_candidate_ids($index,$db,'bike');check(count($pool['ids'])===2000&&$pool['indexed_truncated']&&$pool['pending_truncated'],'finite candidate retrieval');
 $emptyPool=mcp_discovery_candidate_ids($index,$db,'unmatched');check(count($emptyPool['ids'])===1000&&!$emptyPool['indexed_truncated']&&$emptyPool['pending_truncated'],'pending edits included without index matches');$db->exec('DELETE FROM search_index_queue;INSERT INTO search_index_queue VALUES(1),(5000)');$overlap=mcp_discovery_candidate_ids($index,$db,'bike');check(count($overlap['ids'])===1001&&in_array(5000,$overlap['ids'],true)&&!$overlap['pending_truncated'],'pending overlap deduplication');
 invalid(fn()=>mcp_discovery_bounded_search(['q'=>'ab']));invalid(fn()=>mcp_discovery_bounded_search(['q'=>'bike','page'=>10001]));
 $before=$db->query('SELECT total_changes()')->fetchColumn();$r=mcp_discovery_call_tool('catalog_freshness',[]);check($r['collection_paused']===true&&$r['active_cycle']['id']===7&&$r['indexing']['completed_at']===null&&$r['stages'][0]['scan_done']===true,'typed freshness');check($db->query('SELECT total_changes()')->fetchColumn()===$before,'read-only');
 echo json_encode(['definitions'=>true,'validation'=>true,'provider_semantics'=>true,'pagination'=>true,'freshness'=>true,'read_only'=>true]),PHP_EOL;
}finally{unlink($fixture.'/catalog-migration/filter-options.php');rmdir($fixture.'/catalog-migration');rmdir($fixture);}
