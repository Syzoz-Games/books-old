<?php
declare(strict_types=1);
require __DIR__.'/site/mcp-discovery-tools.php';
function verify(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);}
function fixture(array $indexed,array $pending,string $ready='1'):array {
 $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION];
 $index=new PDO('sqlite::memory:',null,null,$options);
 $index->exec('CREATE TABLE state(k TEXT PRIMARY KEY,v TEXT);CREATE VIRTUAL TABLE search_ids USING fts5(title)');
 $q=$index->prepare('INSERT INTO state VALUES(?,?)');$q->execute(['ready',$ready]);
 $q=$index->prepare('INSERT INTO search_ids(rowid,title) VALUES(?,?)');foreach($indexed as $id=>$title)$q->execute([$id,$title]);
 $db=new PDO('sqlite::memory:',null,null,$options);$db->exec('CREATE TABLE search_index_queue(game_id INTEGER PRIMARY KEY)');
 $q=$db->prepare('INSERT INTO search_index_queue VALUES(?)');foreach($pending as $id)$q->execute([$id]);
 return [$index,$db];
}
[$index,$db]=fixture([5=>'bike',2=>'bike',8=>'unrelated'],[5,9,11]);
$r=mcp_discovery_candidate_ids($index,$db,'bike');
verify($r['ids']===[2,5,9,11],'Indexed IDs ordered; pending IDs appended; overlap deduplicated');
verify($r['indexed_candidates']===2&&$r['pending_candidates']===3,'Pool counts describe retrieval, not matching game count');
verify(!$r['indexed_truncated']&&!$r['pending_truncated'],'Complete bounded retrieval');
$r=mcp_discovery_candidate_ids($index,$db,'missing');
verify($r['ids']===[5,9,11],'Pending changes retained even without any old indexed match');
try{$index->exec("INSERT INTO state VALUES('write','bad')");throw new RuntimeException('Index connection was writable');}catch(PDOException $e){}
[$index,$db]=fixture(array_fill_keys(range(1,1000),'bike'),range(1,1000));
$r=mcp_discovery_candidate_ids($index,$db,'bike');verify(count($r['ids'])===1000&&!$r['indexed_truncated']&&!$r['pending_truncated'],'Exact boundary is not truncation');
[$index,$db]=fixture(array_fill_keys(range(1,1001),'bike'),range(2001,3001));
$r=mcp_discovery_candidate_ids($index,$db,'bike');verify(count($r['ids'])===2000&&$r['indexed_truncated']&&$r['pending_truncated'],'Both pools capped with honest truncation');
[$index,$db]=fixture([],[],'0');
try{mcp_discovery_candidate_ids($index,$db,'bike');throw new LogicException('Unready index accepted');}catch(RuntimeException $e){verify(str_contains($e->getMessage(),'not ready'),'Fail closed without index');}
echo json_encode(['ok'=>true,'checks'=>['deterministic_order','pending_edits','deduplication','exact_boundary','truncation','read_only_index','unready_index']]),PHP_EOL;
