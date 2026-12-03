<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';require __DIR__.'/transactions.php';
// Exercise the exact candidate with isolated queue/index storage, never the production search index.
$source=file_get_contents(__DIR__.'/search-sync.php');eval(substr(str_replace('search_index_queue','pipeline_search_test_queue',$source),5));
function index_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$d=catalog_v2_db();$file=__DIR__.'/search-index.sqlite3';if(file_exists($file))throw new RuntimeException('Isolated index path already exists');
$cycle=random_int(4000000000,4100000000);$first=4294967290;$later=4294967291;
$d->exec('CREATE TABLE pipeline_search_test_queue LIKE search_index_queue');
try{
 $s=new PDO('sqlite:'.$file);$s->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$s->exec("CREATE TABLE state(k TEXT PRIMARY KEY,v TEXT);INSERT INTO state VALUES('ready','1'),('similar_ready','1')");
 foreach(['search_ids','similar_mobile','similar_windows'] as $table){$s->exec('CREATE VIRTUAL TABLE '.$table.' USING fts5(package,title,developer)');$s->exec("INSERT INTO $table(rowid,package,title,developer) VALUES($first,'test','stale','test')");}
 $d->prepare('INSERT INTO pipeline_search_test_queue(game_id,revision) VALUES(?,2),(?,1)')->execute([$first,$later]);$d->prepare('INSERT INTO pipeline_index_items(cycle_id,game_id,revision) VALUES(?,?,1)')->execute([$cycle,$first]);
 v2_search_acknowledge($d,[['game_id'=>$first,'revision'=>1]]);index_check((int)$d->query("SELECT revision FROM pipeline_search_test_queue WHERE game_id=$first")->fetchColumn()===2,'Older acknowledgement erased newer edit');
 $result=v2_search_sync(1,$cycle);index_check($result['state']==='ready'&&$result['processed']===1,'Bounded index did not finish');index_check((int)$d->query("SELECT COUNT(*) FROM pipeline_search_test_queue WHERE game_id=$later")->fetchColumn()===1,'Newer unscoped work lost');
 foreach(['search_ids','similar_mobile','similar_windows'] as $table)index_check((int)$s->query("SELECT COUNT(*) FROM $table WHERE rowid=$first")->fetchColumn()===0,'Deleted identity retained in index');
 $q=$d->prepare('SELECT COUNT(*) FROM pipeline_index_items WHERE cycle_id=?');$q->execute([$cycle]);index_check((int)$q->fetchColumn()===0,'Index receipt not acknowledged');
 // Edit arriving after SQLite commit must survive acknowledgement of the earlier row.
 $d->prepare('INSERT INTO pipeline_search_test_queue(game_id,revision) VALUES(?,3)')->execute([$first]);
 $d->prepare('INSERT INTO pipeline_index_items(cycle_id,game_id,revision) VALUES(?,?,2)')->execute([$cycle,$first]);
 v2_search_acknowledge($d,[['game_id'=>$first,'revision'=>2]],$cycle);
 index_check((int)$d->query("SELECT revision FROM pipeline_search_test_queue WHERE game_id=$first")->fetchColumn()===3,'Post-index edit was erased');
 $q->execute([$cycle]);index_check((int)$q->fetchColumn()===0,'Captured revision did not finish independently of newer edit');
 // A crash after SQLite commit, before queue acknowledgement, safely replays the same row.
 $d->prepare('INSERT INTO pipeline_index_items(cycle_id,game_id,revision) VALUES(?,?,3)')->execute([$cycle,$first]);
 $replay=v2_search_sync(1,$cycle);index_check($replay['state']==='ready'&&$replay['processed']===1,'Committed SQLite row could not replay');
 // Recovery also handles old split acknowledgements (queue committed before scope acknowledgement).
 $d->prepare('INSERT INTO pipeline_index_items(cycle_id,game_id,revision) VALUES(?,?,4)')->execute([$cycle,$first]);
 $recovery=v2_search_sync(1,$cycle);index_check($recovery['state']==='ready'&&$recovery['processed']===0,'Acknowledged orphan scope blocked completion');
 echo json_encode(['ok'=>true,'finite_scope'=>true,'new_edits_preserved'=>true,'exact_revision_ack'=>true,'index_delete'=>true,'completion'=>true,'post_commit_edit_preserved'=>true,'crash_replay'=>true,'orphan_scope_recovered'=>true]),PHP_EOL;
}finally{
 $d->prepare('DELETE FROM pipeline_index_items WHERE cycle_id=?')->execute([$cycle]);$d->exec('DROP TABLE pipeline_search_test_queue');$s=null;if(file_exists($file))unlink($file);
}
