<?php
declare(strict_types=1);
require __DIR__.'/store-notifications.php';
function notice_check(bool $ok,string $message):void{if(!$ok)throw new LogicException($message);}
$path=tempnam(sys_get_temp_dir(),'notification-remove-');
try{
 $db=new PDO('sqlite:'.$path);$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
 // Exact pre-migration inbox definition: existing read/unread state must survive.
 $db->exec('CREATE TABLE inbox(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,platform TEXT NOT NULL,developer TEXT NOT NULL,package TEXT NOT NULL,title TEXT NOT NULL,icon TEXT,found_at INTEGER NOT NULL,read_at INTEGER,UNIQUE(user_id,platform,developer,package))');
 $db->exec("INSERT INTO inbox(user_id,platform,developer,package,title,found_at,read_at) VALUES(1,'mobile','Legacy','com.legacy.game','Legacy game',1,2)");
 $catalog=[['package'=>'com.example.existing','title'=>'Existing','icon'=>null]];
 $games=function(array $store)use(&$catalog){return $catalog;};$service=new StoreNotifications($db,$games);
 notice_check($service->feed(1)['read_count']===1,'Migration lost old read notification');
 new StoreNotifications(new PDO('sqlite:'.$path),$games);
 $store=['platform'=>'mobile','developer'=>'Example','seed'=>'com.example.existing'];
 $service->follow(1,$store,100);$service->follow(2,$store,100);
 $catalog[]=['package'=>'com.example.new','title'=>'New game','icon'=>null];$catalog[]=['package'=>'com.example.unread','title'=>'Unread game','icon'=>null];
 $service->refresh(1,200);$service->refresh(2,200);
 $feed=$service->feed(1);$ids=array_column($feed['items'],'id','package');$new=(int)$ids['com.example.new'];$unread=(int)$ids['com.example.unread'];
 notice_check($feed['unread']===2&&$feed['read_count']===1,'Wrong migrated feed counters');
 $service->dismiss(1,$unread,210);notice_check($service->feed(1)['unread']===2,'Unread notification was removed');
 $service->mark(1,$new,true,210);$service->dismiss(2,$new,211);
 notice_check(in_array($new,array_column($service->feed(1)['items'],'id'),true),'Another account dismissed owner notification');
 $service->dismiss(1,$new,212);$service->dismiss(1,$new,213);
 notice_check((int)$db->query('SELECT dismissed_at FROM inbox WHERE id='.$new)->fetchColumn()===212,'Repeated dismissal was not idempotent');
 $service->mark(1,$new,false,214);notice_check($service->feed(1)['unread']===1,'Mark unread resurrected a dismissed notification');
 $service->refresh(1,300);notice_check(!in_array($new,array_column($service->feed(1)['items'],'id'),true),'Refresh resurrected dismissed alert');
 $followId=(int)$service->feed(1)['stores'][0]['id'];$service->unfollow(1,$followId);$service->follow(1,$store,301);
 // Even if provider temporarily omits the game at refollow, the tombstone stays.
 $db->prepare('DELETE FROM seen WHERE follow_id=? AND package=?')->execute([(int)$service->feed(1)['stores'][0]['id'],'com.example.new']);
 $service->refresh(1,400);notice_check(!in_array($new,array_column($service->feed(1)['items'],'id'),true),'Refollow resurrected dismissed alert');
 $put=$db->prepare("INSERT INTO inbox(user_id,platform,developer,package,title,found_at,read_at) VALUES(1,'mobile','Example',?,'Read test',500,501)");
 for($i=0;$i<35;$i++)$put->execute(['com.page.game'.$i]);
 $before=$service->feed(1);$through=$before['latest_id'];notice_check($before['next_before']!==null&&$before['read_count']===36,'Paginated read fixture failed');
 $put->execute(['com.page.later']);$later=(int)$db->lastInsertId();
 $service->clearRead(1,$through,600);$service->clearRead(1,$through,601);
 $after=$service->feed(1);notice_check($after['read_count']===1&&$after['unread']===1,'Clear read changed unread/newer items or missed an earlier page');
 notice_check(array_column($after['items'],'id')===[$later,$unread],'Clear read did not respect snapshot boundary');
 notice_check($service->feed(2)['unread']===2&&count($service->feed(2)['items'])===2,'Clear read changed another account');
 $reloaded=new StoreNotifications(new PDO('sqlite:'.$path),$games);$reloaded->refresh(1,700);
 notice_check(array_column($reloaded->feed(1)['items'],'id')===[$later,$unread],'Removed notifications returned after reconnect/refresh');
 notice_check(array_column($reloaded->feed(1,true)['items'],'id')===[$unread],'Unread feed includes dismissed/read items');
 $reloaded->clearRead(1,$later,710);$reloaded->mark(1,$unread,true,711);$reloaded->clearRead(1,$unread,712);
 $empty=$reloaded->feed(1);notice_check($empty['items']===[]&&$empty['latest_id']===0&&$empty['read_count']===0&&$empty['unread']===0,'Empty feed counts incorrect');
 echo json_encode(['ok'=>true,'legacy_migration'=>true,'account_isolation'=>true,'read_only_dismissal'=>true,'idempotent'=>true,'clear_all_pages'=>true,'newer_and_unread_preserved'=>true,'refresh_refollow_reconnect_persisted'=>true,'isolated_sqlite_only'=>true]),PHP_EOL;
}finally{unset($service,$reloaded,$db);@unlink($path);@unlink($path.'-wal');@unlink($path.'-shm');}
