<?php
require __DIR__.'/country-filter.php';
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
function v2_query($sql,$args=[]){global $db;$s=$db->prepare($sql);$s->execute($args);return $s;}
$db->exec("CREATE TABLE game_metrics(game_id INTEGER PRIMARY KEY,rating_source TEXT,rating_scope TEXT,rating REAL,rating_count INT,rating_checked_at INT);CREATE TABLE game_market_ratings(game_id INT,market_code TEXT,rating REAL,status TEXT,checked_at INT);CREATE TABLE rating_markets(code TEXT,name TEXT);CREATE TABLE games(id INT);
INSERT INTO rating_markets VALUES('US','United States'),('BR','Brazil');
INSERT INTO games VALUES(1),(2),(3),(4),(5),(6),(7),(8);
INSERT INTO game_metrics VALUES(1,'google_play','US',4.5,10,200),(2,'google_play','US',NULL,0,200),(3,'google_play','US',4.5,10,100),(4,'google_play','US',4.5,10,200),(5,'apkpure','APK',4.5,10,200),(6,'google_play','US',4.5,10,200);
INSERT INTO game_market_ratings VALUES(1,'US',NULL,'not_rated',100),(2,'US',4.5,'ok',100),(3,'US',NULL,'not_rated',200),(4,'US',NULL,'not_rated',200),(5,'BR',4,'ok',100),(7,'BR',NULL,'not_rated',100),(8,'BR',NULL,'unavailable',NULL);");
foreach(['US'=>[1,6],'BR'=>[5],'US,BR'=>[1,5,6],'none'=>[2,3,4,7,8],'none,BR'=>[2,3,4,5,7,8]] as $filter=>$expected){$args=[];$where=v2_country_condition(v2_country_filter($filter),$args);$ids=array_map('intval',v2_query('SELECT g.id FROM games g WHERE '.$where.' ORDER BY g.id',$args)->fetchAll(PDO::FETCH_COLUMN));if($ids!==$expected)throw new Exception($filter.' mismatch '.json_encode($ids));}
echo "US canonical scores, latest zero, regional ties, multi-country union, unrelated APK source, None and unknown: passed\n";
$db->exec("INSERT INTO rating_markets VALUES('GB','United Kingdom'); INSERT INTO games VALUES(9),(10),(11);INSERT INTO game_metrics VALUES(9,'google_play','GB',4.7,20,300),(10,'google_play','GB',NULL,0,300),(11,'google_play','GB',4.7,20,200);INSERT INTO game_market_ratings VALUES(10,'GB',4.7,'ok',200),(11,'GB',NULL,'not_rated',300)");
foreach(['GB'=>[9],'none'=>[2,3,4,7,8,10,11],'GB,US'=>[1,6,9]] as $filter=>$expected){$args=[];$where=v2_country_condition(v2_country_filter($filter),$args);$ids=array_map('intval',v2_query('SELECT g.id FROM games g WHERE '.$where.' ORDER BY g.id',$args)->fetchAll(PDO::FETCH_COLUMN));if($ids!==$expected)throw new Exception($filter.' foreign mismatch '.json_encode($ids));}
echo "Foreign canonical scores, country options, latest zero and None: passed\n";
