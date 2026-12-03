<?php
declare(strict_types=1);require_once __DIR__.'/bootstrap.php';require_once __DIR__.'/transactions.php';
/** Acknowledge only the exact indexed revision; newer edits remain queued. */
function v2_search_acknowledge(PDO $m,array $rows,?int $cycle=null):void {
 if($cycle!==null&&$cycle<1)throw new InvalidArgumentException('Invalid index cycle');
 v2_atomic($m,function()use($m,$rows,$cycle){
  $ack=$m->prepare('DELETE FROM search_index_queue WHERE game_id=? AND revision=?');
  $scope=$cycle===null?null:$m->prepare('DELETE FROM pipeline_index_items WHERE cycle_id=? AND game_id=? AND revision<=?');
  foreach($rows as $r){$ack->execute([$r['game_id'],$r['revision']]);if($scope)$scope->execute([$cycle,$r['game_id'],$r['revision']]);}
 });
}
/** Bounded, resumable maintenance; SQLite commits before the MariaDB queue is acknowledged. */
function v2_search_sync(int $seconds=10,?int $cycle=null):array {
 if($cycle!==null&&$cycle<1)throw new InvalidArgumentException('Invalid index cycle');
 if($seconds<1||$seconds>30)throw new InvalidArgumentException('Invalid maintenance budget');
 $m=catalog_v2_db();if($m->inTransaction())throw new LogicException('Search maintenance requires committed source records');
 $lock=fopen(__DIR__.'/search-build.lock','c');if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return ['state'=>'busy','processed'=>0];}
 try{
  $s=new PDO('sqlite:'.__DIR__.'/search-index.sqlite3',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$s->exec('PRAGMA busy_timeout=5000');
  if($s->query("SELECT v FROM state WHERE k='ready'")->fetchColumn()!=='1'||$s->query("SELECT v FROM state WHERE k='similar_ready'")->fetchColumn()!=='1')throw new RuntimeException('Build both search indexes before incremental maintenance');
  $deletes=[];$puts=[];foreach(['search_ids','similar_mobile','similar_windows'] as $table){$deletes[$table]=$s->prepare('DELETE FROM '.$table.' WHERE rowid=?');$puts[$table]=$s->prepare('INSERT INTO '.$table.'(rowid,package,title,developer) VALUES(?,?,?,?)');}
  $deadline=microtime(true)+$seconds;$done=0;
  if($cycle!==null){$q=$m->prepare('DELETE i FROM pipeline_index_items i LEFT JOIN search_index_queue q ON q.game_id=i.game_id WHERE i.cycle_id=? AND q.game_id IS NULL');$q->execute([$cycle]);}
  do{
   $sql='SELECT q.game_id,q.revision,g.package,g.title,g.developer,g.platform FROM search_index_queue q'.($cycle===null?'':' JOIN pipeline_index_items i ON i.game_id=q.game_id AND i.cycle_id='.$cycle).' LEFT JOIN games g ON g.id=q.game_id ORDER BY q.game_id LIMIT 500';$rows=$m->query($sql)->fetchAll();if(!$rows)break;
   $s->beginTransaction();try{foreach($rows as $r){foreach($deletes as $delete)$delete->execute([$r['game_id']]);if($r['package']!==null){$values=[$r['game_id'],$r['package'],$r['title'],$r['developer']];$puts['search_ids']->execute($values);$puts['similar_'.$r['platform']]->execute($values);}}$s->commit();}catch(Throwable $e){if($s->inTransaction())$s->rollBack();throw $e;}
   v2_search_acknowledge($m,$rows,$cycle);$done+=count($rows);
  }while(microtime(true)<$deadline);
  $pending=(int)$m->query($cycle===null?'SELECT COUNT(*) FROM search_index_queue':'SELECT COUNT(*) FROM pipeline_index_items WHERE cycle_id='.$cycle)->fetchColumn();return ['state'=>$pending?'pending':'ready','processed'=>$done,'pending'=>$pending];
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}
if(PHP_SAPI==='cli'&&realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){echo json_encode(v2_search_sync(),JSON_THROW_ON_ERROR),PHP_EOL;}
