<?php
declare(strict_types=1);
/** Disposable ID-only browse snapshots. Catalog rows and history are never copied or changed. */
function v2_group_snapshot_root():string {
 $dir=__DIR__.'/group-snapshots';if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Cannot create group cache');return $dir;
}
function v2_group_snapshot_key(string $kind,array $params):string {
 $defaults=['availability'=>'all','platform'=>'all','order'=>'created','category'=>'game','engine'=>'','q'=>'','from'=>'','to'=>'','countries'=>''];$params=array_intersect_key($params,$defaults)+$defaults;ksort($params);
 return hash('sha256',json_encode([2,$kind,$params],JSON_THROW_ON_ERROR));
}
function v2_group_snapshot_open(string $kind,array $params):array {
 $dir=v2_group_snapshot_root();$key=v2_group_snapshot_key($kind,$params);$requested=$params['_group_snapshot']??'';
 if(!is_string($requested)||($requested!==''&&!preg_match('/^[a-f0-9]{32}$/D',$requested)))throw new InvalidArgumentException('Invalid group snapshot');
 if(PHP_SAPI!=='cli'&&$requested===''&&is_file($dir.'/'.$key.'.queued')&&filemtime($dir.'/'.$key.'.queued')>time()-600)return ['pending'=>true];
 if(PHP_SAPI!=='cli'&&$requested===''&&is_file($dir.'/'.$key.'.error')&&filemtime($dir.'/'.$key.'.error')>time()-30)throw new RuntimeException('Group preparation failed; retry shortly');
 $id=$requested;
 if($id===''&&empty($params['_group_refresh'])){$latest=@file_get_contents($dir.'/'.$key.'.latest');if($latest!==false&&preg_match('/^[a-f0-9]{32}$/D',$latest))$id=$latest;}
 if($id!==''){
  $raw=@file_get_contents($dir.'/'.$id.'.json');$meta=$raw===false?null:json_decode($raw,true);
  if(is_array($meta)&&($meta['key']??null)===$key&&($meta['created']??0)>time()-($requested!==''?7200:900)){
   $stream=@fopen($dir.'/'.$id.'.ids','rb');
   if($stream!==false){@touch($dir.'/'.$id.'.json');return ['meta'=>$meta,'stream'=>$stream];}
  }
  // Expiry is explicit: never mix old group membership with a newly built list.
  if($requested!=='')return ['expired'=>true];
 }
 $lock=fopen($dir.'/'.$key.'.lock','c');if(!$lock)throw new RuntimeException('Cannot lock group cache');
 if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return ['pending'=>true];}
 // Recheck after acquiring the builder lock (another request may have published).
 if(empty($params['_group_refresh'])){
  $latest=@file_get_contents($dir.'/'.$key.'.latest');
  if($latest!==false&&preg_match('/^[a-f0-9]{32}$/D',$latest)){
   $raw=@file_get_contents($dir.'/'.$latest.'.json');$m=$raw===false?null:json_decode($raw,true);
   if(is_array($m)&&($m['key']??null)===$key&&($m['created']??0)>time()-900&&($stream=@fopen($dir.'/'.$latest.'.ids','rb'))!==false){fclose($lock);return ['meta'=>$m,'stream'=>$stream];}
  }
 }
 if(PHP_SAPI!=='cli'){
  $request=$dir.'/'.$key.'.request';file_put_contents($request,json_encode(['kind'=>$kind,'params'=>array_diff_key($params,['_group_snapshot'=>true])],JSON_THROW_ON_ERROR));chmod($request,0600);touch($dir.'/'.$key.'.queued');
  $command='/usr/local/bin/php '.escapeshellarg(__DIR__.'/group-snapshot-worker.php').' '.escapeshellarg($key).' > '.escapeshellarg($dir.'/'.$key.'.log').' 2>&1 < /dev/null &';
  flock($lock,LOCK_UN);fclose($lock);exec($command);return ['pending'=>true];
 }
 return ['build'=>true,'lock'=>$lock,'key'=>$key,'id'=>bin2hex(random_bytes(16))];
}
function v2_group_snapshot_publish(array $handle,string $table,string $column,array $groups,int $games):array {
 if(!in_array([$table,$column],[['category_selected','category'],['niche_selected','family_key']],true))throw new LogicException('Invalid snapshot table');
 $dir=v2_group_snapshot_root();$id=$handle['id'];$path=$dir.'/'.$id.'.ids';$file=fopen($path.'.partial','wb');if(!$file)throw new RuntimeException('Cannot write snapshot');chmod($path.'.partial',0600);
 try{
  $offset=0;$offsets=[];$db=catalog_v2_db();$buffered=$db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);$db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);$q=v2_query('SELECT '.$column.' group_key,game_id FROM '.$table.' ORDER BY '.$column.',position');
  while($row=$q->fetch(PDO::FETCH_ASSOC)){$key=(string)$row['group_key'];if(!isset($offsets[$key]))$offsets[$key]=$offset;$bytes=pack('V',(int)$row['game_id']);if(fwrite($file,$bytes)!==4)throw new RuntimeException('Incomplete snapshot write');$offset+=4;}
  $q->closeCursor();$db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);
  fclose($file);$file=null;if($offset!==$games*4)throw new RuntimeException('Snapshot coverage mismatch');
  foreach($groups as &$g){$g['offset']=$offsets[(string)$g['key']];unset($g['key']);}unset($g);
  $meta=['id'=>$id,'key'=>$handle['key'],'created'=>time(),'games'=>$games,'groups'=>$groups];
  if(!rename($path.'.partial',$path))throw new RuntimeException('Cannot publish snapshot');
  $json=$dir.'/'.$id.'.json';if(file_put_contents($json.'.partial',json_encode($meta,JSON_THROW_ON_ERROR))===false)throw new RuntimeException('Cannot write snapshot metadata');chmod($json.'.partial',0600);rename($json.'.partial',$json);
  $latest=$dir.'/'.$handle['key'].'.latest';file_put_contents($latest.'.partial',$id);chmod($latest.'.partial',0600);rename($latest.'.partial',$latest);
  $stream=fopen($path,'rb');v2_group_snapshot_prune($id);return ['meta'=>$meta,'stream'=>$stream];
 }finally{if(isset($q))$q->closeCursor();if(isset($db,$buffered))$db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);if(is_resource($file))fclose($file);if(is_file($path.'.partial'))unlink($path.'.partial');}
}
function v2_group_snapshot_prune(string $keep):void {
 $dir=v2_group_snapshot_root();$files=glob($dir.'/*.json')?:[];$size=0;$entries=[];
 foreach($files as $file){$id=basename($file,'.json');$bytes=(int)@filesize($file)+(int)@filesize($dir.'/'.$id.'.ids')+(int)@filesize($dir.'/'.$id.'.db');$size+=$bytes;$entries[]=[$file,$id,$bytes,(int)@filemtime($file)];}
 usort($entries,fn($a,$b)=>$a[3]<=>$b[3]);
 foreach($entries as [$file,$id,$bytes,$at])if($id!==$keep&&($at<time()-7200||$size>128*1024*1024)){@unlink($file);@unlink($dir.'/'.$id.'.ids');@unlink($dir.'/'.$id.'.db');$size-=$bytes;}
 foreach(glob($dir.'/*.partial')?:[] as $partial)if((int)@filemtime($partial)<time()-7200)@unlink($partial);
 // Tiny pointer/lock files outlive a snapshot only briefly; never remove a held lock.
 foreach(glob($dir.'/*.latest')?:[] as $pointer)if((int)@filemtime($pointer)<time()-86400){$lock=@fopen(substr($pointer,0,-7).'.lock','c');if($lock&&flock($lock,LOCK_EX|LOCK_NB)){@unlink($pointer);flock($lock,LOCK_UN);}if($lock)fclose($lock);}
}
function v2_group_snapshot_ids($stream,int $offset,int $count):array {
 if($count===0)return [];if(fseek($stream,$offset)!==0)throw new RuntimeException('Invalid snapshot offset');$bytes='';while(strlen($bytes)<$count*4){$part=fread($stream,$count*4-strlen($bytes));if($part===false||$part==='')throw new RuntimeException('Incomplete snapshot');$bytes.=$part;}return array_values(unpack('V*',$bytes));
}
function v2_group_snapshot_page(array $snapshot,string $group,int $page):array {
 if(isset($snapshot['pending']))return ['pending'=>true];if(isset($snapshot['expired']))return ['expired'=>true];
 $m=$snapshot['meta'];$stream=$snapshot['stream'];
 try{
  if(!empty($m['sqlite']))return v2_niche_snapshot_page($m,$stream,$group,$page);
  $extra=['snapshot'=>$m['id'],'snapshot_at'=>$m['created']];
  if($group!==''){
   $found=null;foreach($m['groups'] as $g)if($g['id']===$group){$found=$g;break;}
   if($found===null)throw new InvalidArgumentException('Unknown snapshot group');$total=$found['matching'];$pages=max(1,(int)ceil($total/100));$page=min($page,$pages);$start=($page-1)*100;
   return ['games'=>v2_hydrate_cards(v2_group_snapshot_ids($stream,$found['offset']+$start*4,min(100,$total-$start))),'total'=>$total,'page'=>$page,'pages'=>$pages]+$extra;
  }
  $total=count($m['groups']);$pages=max(1,(int)ceil($total/24));$page=min($page,$pages);$groups=array_slice($m['groups'],($page-1)*24,24);$ids=[];$previews=[];
  foreach($groups as $g){$preview=v2_group_snapshot_ids($stream,$g['offset'],min(6,$g['matching']));$previews[$g['id']]=$preview;array_push($ids,...$preview);}
  $by=array_column(v2_hydrate_cards($ids),null,'id');
  foreach($groups as &$g){$g['preview']=array_values(array_filter(array_map(fn($id)=>$by[$id]??null,$previews[$g['id']])));unset($g['offset']);}unset($g);
  return ['groups'=>$groups,'total'=>$total,'games'=>$m['games'],'page'=>$page,'pages'=>$pages,'page_size'=>24]+$extra;
 }finally{fclose($stream);}
}
/** Stream the largest niche selections: one small descriptor per group, on disk. */
function v2_niche_snapshot_publish(array $handle,int $games):array {
 $dir=v2_group_snapshot_root();$id=$handle['id'];$file=fopen($dir.'/'.$id.'.ids.partial','wb');chmod($dir.'/'.$id.'.ids.partial',0600);
 $db=new PDO('sqlite:'.$dir.'/'.$id.'.db.partial',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);chmod($dir.'/'.$id.'.db.partial',0600);
 $db->exec('PRAGMA journal_mode=OFF');$db->exec('PRAGMA cache_size=-4096');$db->exec('CREATE TABLE groups(k INTEGER PRIMARY KEY,n INTEGER NOT NULL,p INTEGER NOT NULL,o INTEGER NOT NULL,platforms INTEGER NOT NULL,categories INTEGER NOT NULL,category TEXT)');$db->beginTransaction();$put=$db->prepare('INSERT INTO groups VALUES(?,?,?,?,?,?,?)');
 $mysql=catalog_v2_db();$buffered=$mysql->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);$mysql->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
 $q=null;$key=null;$n=0;$offset=0;$start=0;$position=0;$platforms=[];$categories=[];$total=0;
 try{
  $q=v2_query('SELECT family_key,game_id,position,platform,category FROM niche_selected ORDER BY family_key,position');
  while($r=$q->fetch(PDO::FETCH_ASSOC)){
   $next=(int)$r['family_key'];if($key!==$next){if($key!==null){$put->execute([$key,$n,$position,$start,count($platforms),count($categories),$n>1&&count($categories)===1?(string)array_key_first($categories):null]);$total++;}$key=$next;$n=0;$start=$offset;$position=(int)$r['position'];$platforms=[];$categories=[];}
   $n++;$platforms[$r['platform']]=true;if($r['category']!==null)$categories[$r['category']]=true;
   if(fwrite($file,pack('V',(int)$r['game_id']))!==4)throw new RuntimeException('Incomplete niche snapshot');$offset+=4;
  }
  if($key!==null){$put->execute([$key,$n,$position,$start,count($platforms),count($categories),$n>1&&count($categories)===1?(string)array_key_first($categories):null]);$total++;}
  $q->closeCursor();$mysql->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);
  if($offset!==$games*4)throw new RuntimeException('Niche snapshot coverage mismatch');
  $db->exec('CREATE INDEX group_position ON groups(p)');$db->commit();$put=null;$db=null;fclose($file);$file=null;
  rename($dir.'/'.$id.'.ids.partial',$dir.'/'.$id.'.ids');rename($dir.'/'.$id.'.db.partial',$dir.'/'.$id.'.db');
  $meta=['id'=>$id,'key'=>$handle['key'],'created'=>time(),'games'=>$games,'group_count'=>$total,'sqlite'=>true];
  file_put_contents($dir.'/'.$id.'.json.partial',json_encode($meta,JSON_THROW_ON_ERROR));chmod($dir.'/'.$id.'.json.partial',0600);rename($dir.'/'.$id.'.json.partial',$dir.'/'.$id.'.json');
  $latest=$dir.'/'.$handle['key'].'.latest';file_put_contents($latest.'.partial',$id);chmod($latest.'.partial',0600);rename($latest.'.partial',$latest);
  $stream=fopen($dir.'/'.$id.'.ids','rb');v2_group_snapshot_prune($id);return ['meta'=>$meta,'stream'=>$stream];
 }finally{if($q)$q->closeCursor();$mysql->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);if(is_resource($file))fclose($file);$put=null;$db=null;foreach(['ids','db','json'] as $ext)if(is_file($dir.'/'.$id.'.'.$ext.'.partial'))unlink($dir.'/'.$id.'.'.$ext.'.partial');}
}
function v2_niche_snapshot_page(array $m,$stream,string $group,int $page):array {
 $path=v2_group_snapshot_root().'/'.$m['id'].'.db';if(!is_file($path))return ['expired'=>true];$db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('PRAGMA query_only=ON');$db->exec('PRAGMA cache_size=-2048');$extra=['snapshot'=>$m['id'],'snapshot_at'=>$m['created']];
 if($group!==''){
  if(preg_match('/^[a-f0-9]{20}$/D',$group))$key=v2_query('SELECT id FROM niche_families WHERE source_id=UNHEX(?)',[$group])->fetchColumn();
  elseif(str_starts_with($group,'single:')){$id=v2_query('SELECT id FROM games WHERE package=?',[substr($group,7)])->fetchColumn();$key=$id===false?false:-(int)$id;}
  else throw new InvalidArgumentException('Invalid family');
  $q=$db->prepare('SELECT * FROM groups WHERE k=?');$q->execute([$key]);$g=$q->fetch(PDO::FETCH_ASSOC);if(!$g)throw new InvalidArgumentException('Unknown snapshot group');
  $total=(int)$g['n'];$pages=max(1,(int)ceil($total/100));$page=min($page,$pages);$start=($page-1)*100;
  return ['games'=>v2_hydrate_cards(v2_group_snapshot_ids($stream,(int)$g['o']+$start*4,min(100,$total-$start))),'total'=>$total,'page'=>$page,'pages'=>$pages]+$extra;
 }
 $total=$m['group_count'];$pages=max(1,(int)ceil($total/24));$page=min($page,$pages);$rows=$db->query('SELECT * FROM groups ORDER BY p LIMIT 24 OFFSET '.(($page-1)*24))->fetchAll(PDO::FETCH_ASSOC);$all=[];$ids=[];$keys=[];
 foreach($rows as $g){$ids[$g['k']]=v2_group_snapshot_ids($stream,(int)$g['o'],min(6,(int)$g['n']));array_push($all,...$ids[$g['k']]);if($g['k']>0)$keys[]=$g['k'];}
 $by=array_column(v2_hydrate_cards($all),null,'id');$families=$keys?array_column(v2_query('SELECT id,LOWER(HEX(source_id)) source_id,name FROM niche_families WHERE id IN ('.implode(',',array_fill(0,count($keys),'?')).')',$keys)->fetchAll(),null,'id'):[];$groups=[];
 foreach($rows as $g){$preview=array_values(array_filter(array_map(fn($id)=>$by[$id]??null,$ids[$g['k']])));$family=$families[$g['k']]??null;$groups[]=['id'=>$family['source_id']??('single:'.($preview[0]['package']??'')),'matching'=>(int)$g['n'],'position'=>(int)$g['p'],'name'=>($family['name']??'')?:($preview[0]['title']??'Game'),'preview'=>$preview,'scope'=>$g['platforms']>1?'Mobile + Steam':(($preview[0]['platform']??'')==='windows'?'Steam':'Mobile'),'category_label'=>$g['categories']>1?'Across categories':ucwords(str_replace('_',' ',preg_replace('/^game_/','',$g['category']??$preview[0]['category']??'')))];}
 return ['groups'=>$groups,'total'=>$total,'games'=>$m['games'],'page'=>$page,'pages'=>$pages,'page_size'=>24]+$extra;
}
