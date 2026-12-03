<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';require __DIR__.'/metric-page.php';
function v2_query(string $sql,array $args=[]):PDOStatement{$q=catalog_v2_db()->prepare($sql);$q->execute($args);return $q;}
$d=catalog_v2_db();$d->exec('CREATE TEMPORARY TABLE games(id INT PRIMARY KEY,package VARCHAR(250),platform VARCHAR(16),availability VARCHAR(16),release_ts BIGINT NULL,INDEX(package)) ENGINE=InnoDB');
$d->exec('CREATE TEMPORARY TABLE game_metrics(game_id INT PRIMARY KEY,installs BIGINT NULL,rating_count BIGINT NULL,INDEX most_installed(installs,game_id),INDEX most_rated(rating_count,game_id)) ENGINE=InnoDB');
$d->exec('CREATE TEMPORARY TABLE game_commerce(game_id INT PRIMARY KEY,is_free TINYINT NULL) ENGINE=InnoDB');
$g=$d->prepare('INSERT INTO games VALUES(?,?,?,?,?)');$m=$d->prepare('INSERT INTO game_metrics VALUES(?,?,?)');$c=$d->prepare('INSERT INTO game_commerce VALUES(?,?)');$d->beginTransaction();
for($i=1;$i<=1200;$i++){$g->execute([$i,'com.fixture.'.str_pad((string)(1201-$i),4,'0',STR_PAD_LEFT),$i%3?'mobile':'windows',$i%5?'live':'removed',$i%11?1600000000+($i%19)*86400:null]);$m->execute([$i,$i%7?intdiv($i%91,7)*100:null,$i%9?intdiv($i%57,3):null]);$c->execute([$i,$i%13?$i%2:null]);}$d->commit();
$cases=0;$tie='g.release_ts IS NULL,g.release_ts DESC,g.package';
foreach(['all','mobile','windows'] as $platform)foreach(['all','live','removed'] as $availability)foreach([0,1] as $free){$where=['c.is_free=?'];$args=[$free];if($platform!=='all'){$where[]='g.platform=?';$args[]=$platform;}if($availability!=='all'){$where[]='g.availability=?';$args[]=$availability;}$base=' FROM game_metrics m FORCE INDEX(most_installed) STRAIGHT_JOIN games g ON g.id=m.game_id JOIN game_commerce c ON c.game_id=g.id WHERE '.implode(' AND ',$where);
 foreach([0,75,100,300,1000] as $offset){$expected=v2_query('SELECT g.id'.$base.' ORDER BY m.installs IS NULL,m.installs DESC,'.$tie.' LIMIT 100 OFFSET '.$offset,$args)->fetchAll(PDO::FETCH_COLUMN);$actual=array_column(v2_metric_page($base,$args,'installs',$offset,100,$tie),'id');if($actual!==$expected)throw new LogicException('Pricing page parity mismatch: '.json_encode([$platform,$availability,$free,$offset]));$cases++;}
}
// Existing metric callers keep their package tie order and null-band behavior.
foreach(['installs','rating_count'] as $column){$base=' FROM game_metrics m FORCE INDEX('.($column==='installs'?'most_installed':'most_rated').') STRAIGHT_JOIN games g ON g.id=m.game_id';foreach([0,100,1100] as $offset){$expected=v2_query('SELECT g.id'.$base.' ORDER BY m.'.$column.' DESC,g.package LIMIT 100 OFFSET '.$offset)->fetchAll(PDO::FETCH_COLUMN);$actual=array_column(v2_metric_page($base,[],$column,$offset),'id');if($actual!==$expected)throw new LogicException('Existing metric parity changed');$cases++;}}
echo json_encode(['ok'=>true,'cases'=>$cases,'nulls_and_ties'=>true,'temporary_tables_only'=>true]),PHP_EOL;
