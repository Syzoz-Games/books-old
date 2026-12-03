<?php
declare(strict_types=1);
// Execute the canonical query builder against a small SQL fixture, no host DB writes.
$driver=class_exists('Pdo\\Sqlite')?'Pdo\\Sqlite':'PDO';
$d=new $driver('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if(method_exists($d,'createCollation'))$d->createCollation('utf8mb4_bin',fn($a,$b)=>strcmp($a,$b));else $d->sqliteCreateCollation('utf8mb4_bin',fn($a,$b)=>strcmp($a,$b));
$d->exec('CREATE TABLE games(id INTEGER PRIMARY KEY,package TEXT,platform TEXT,developer TEXT,availability TEXT,title TEXT,release_ts INTEGER,store_release_ts INTEGER,first_build_ts INTEGER,release_basis TEXT);CREATE VIEW catalog_cards AS SELECT * FROM games');
$q=$d->prepare('INSERT INTO games VALUES(?,?,?,?,?,?,?,?,?,?)');
$q->execute([1,'com.fixture.store','mobile','Same developer','live','Store',200,200,null,'store']);
$q->execute([2,'com.fixture.update','mobile','Same developer','live','Update fallback',300,null,null,'update']);
$q->execute([3,'com.fixture.build','mobile','Same developer','removed','First build',100,null,100,'first_build']);
$q->execute([4,'com.fixture.unknown','mobile','Same developer','live','Unknown',null,null,null,'unknown']);
function catalog_v2_db():PDO{return $GLOBALS['d'];}
function v2_query(string $sql,array $args=[]):PDOStatement{$q=catalog_v2_db()->prepare($sql);$q->execute($args);return $q;}
function v2_atomic(PDO $db,Closure $run):mixed{return $run();}
$code=file_get_contents(__DIR__.'/developer.php');$code=preg_replace('/require_once __DIR__\.\x27[^\x27]+\x27;/','',$code);eval(substr($code,5));
$r=v2_developer_games(['package'=>'com.fixture.store','order'=>'newest']);
if(array_column($r['games'],'package')!==['com.fixture.update','com.fixture.store','com.fixture.build','com.fixture.unknown'])throw new LogicException('Canonical fallback date ignored in developer order');
if($r['games'][0]['release_basis']!=='update'||$r['total']!==4)throw new LogicException('Date provenance/count lost');
echo "PASS: canonical developer ordering includes update fallback and keeps unknown last\n";
