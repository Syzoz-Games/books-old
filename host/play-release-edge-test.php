<?php
declare(strict_types=1);
require __DIR__.'/play-release-policy.php';
// Independent value-semantics cases only; no host connection or production writes.
class ReleaseEdgePDO extends PDO {
 public function prepare(string $query,array $options=[]):PDOStatement|false {
  return parent::prepare(str_replace(' FOR UPDATE','',$query),$options);
 }
}
$db=new ReleaseEdgePDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE games(id INTEGER PRIMARY KEY,platform TEXT,availability TEXT,store_release_ts INT,release_ts INT,release_basis TEXT);CREATE TABLE install_history_state(game_id INTEGER PRIMARY KEY,first_observed_at INT);CREATE TABLE install_samples(game_id INT,observed_at INT,PRIMARY KEY(game_id,observed_at));CREATE TABLE game_details(game_id INTEGER PRIMARY KEY,updated_date TEXT,updated_source TEXT)');
$db->exec("INSERT INTO games VALUES(1,'mobile','live',NULL,1469750400,'store'),(2,'mobile','live',NULL,NULL,'unknown'),(3,'windows','live',NULL,1500000000,'catalog');INSERT INTO install_history_state VALUES(1,1700000000),(2,NULL),(3,1700000000);INSERT INTO game_details VALUES(1,'2026-12-03','google_play'),(2,'2026-12-03','apkpure')");
$db->beginTransaction();
v2_resolve_play_release($db,1,1796256000);
$legacy=$db->query('SELECT release_ts,release_basis FROM games WHERE id=1')->fetch(PDO::FETCH_ASSOC);
if((int)$legacy['release_ts']!==1469750400||$legacy['release_basis']!=='store')throw new LogicException('Legacy confirmed store release overwritten by fallback');
v2_resolve_play_release($db,2);
if($db->query('SELECT release_ts FROM games WHERE id=2')->fetchColumn()!==null)throw new LogicException('Non-Play update date used as release fallback');
if(v2_resolve_play_release($db,3,1796256000))throw new LogicException('Play resolver changed Steam row');
$before=$db->query('SELECT * FROM games WHERE id=1')->fetch(PDO::FETCH_ASSOC);
v2_resolve_play_release($db,1,1796342400);
if($db->query('SELECT * FROM games WHERE id=1')->fetch(PDO::FETCH_ASSOC)!==$before)throw new LogicException('Repeated fallback moved confirmed date');
$db->exec("INSERT INTO games VALUES(4,'mobile','removed',NULL,1700000000,'update');INSERT INTO install_history_state VALUES(4,1600000000);INSERT INTO game_details VALUES(4,'2026-12-03','google_play')");
$removed=$db->query('SELECT * FROM games WHERE id=4')->fetch(PDO::FETCH_ASSOC);if(v2_resolve_play_release($db,4,1796342400)||$db->query('SELECT * FROM games WHERE id=4')->fetch(PDO::FETCH_ASSOC)!==$removed)throw new LogicException('Removed release changed');
$db->rollBack();
echo json_encode(['ok'=>true,'legacy_confirmed_preserved'=>true,'foreign_update_not_used'=>true,'steam_unchanged'=>true,'fallback_idempotent'=>true,'sqlite_only'=>true]),PHP_EOL;
