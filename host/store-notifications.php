<?php
declare(strict_types=1);

/** Account-scoped inbox. Catalog readers are injected so tests never touch live data. */
final class StoreNotifications {
    private PDO $db;
    private Closure $games;
    public function __construct(PDO $db, callable $games) {
        $this->db=$db; $this->games=Closure::fromCallable($games);
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
        $db->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;
          CREATE TABLE IF NOT EXISTS follows(id INTEGER PRIMARY KEY,user_id INTEGER NOT NULL,platform TEXT NOT NULL,developer TEXT NOT NULL,seed TEXT NOT NULL,followed_at INTEGER NOT NULL,UNIQUE(user_id,platform,developer));
          CREATE TABLE IF NOT EXISTS seen(follow_id INTEGER NOT NULL REFERENCES follows(id) ON DELETE CASCADE,package TEXT NOT NULL,PRIMARY KEY(follow_id,package));
          CREATE TABLE IF NOT EXISTS inbox(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,platform TEXT NOT NULL,developer TEXT NOT NULL,package TEXT NOT NULL,title TEXT NOT NULL,icon TEXT,found_at INTEGER NOT NULL,read_at INTEGER,UNIQUE(user_id,platform,developer,package));
          CREATE INDEX IF NOT EXISTS inbox_feed ON inbox(user_id,id DESC);
          CREATE INDEX IF NOT EXISTS inbox_unread ON inbox(user_id,id DESC) WHERE read_at IS NULL;
          CREATE TABLE IF NOT EXISTS inbox_checks(user_id INTEGER PRIMARY KEY,checked_at INTEGER NOT NULL);');
        // Keep a tombstone: refresh and refollow must never recreate dismissed
        // alerts. Older inboxes migrate once under SQLite's writer lock.
        if(!in_array('dismissed_at',array_column($db->query('PRAGMA table_info(inbox)')->fetchAll(),'name'),true)){
            $this->transaction(function()use($db){
                if(!in_array('dismissed_at',array_column($db->query('PRAGMA table_info(inbox)')->fetchAll(),'name'),true))$db->exec('ALTER TABLE inbox ADD COLUMN dismissed_at INTEGER');
            });
        }
        $db->exec('CREATE INDEX IF NOT EXISTS inbox_visible_feed ON inbox(user_id,id DESC) WHERE dismissed_at IS NULL;
          CREATE INDEX IF NOT EXISTS inbox_visible_unread ON inbox(user_id,id DESC) WHERE dismissed_at IS NULL AND read_at IS NULL;');
    }
    private function q(string $sql,array $args=[]):PDOStatement {
        $s=$this->db->prepare($sql);foreach($args as $i=>$v)$s->bindValue($i+1,$v,is_int($v)?PDO::PARAM_INT:($v===null?PDO::PARAM_NULL:PDO::PARAM_STR));$s->execute();return $s;
    }
    private function transaction(callable $fn) {
        $this->db->exec('BEGIN IMMEDIATE');try{$r=$fn();$this->db->exec('COMMIT');return $r;}catch(Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    public function follow(int $user,array $store,int $now):void {
        $this->transaction(function()use($user,$store,$now){
            if($this->q('SELECT id FROM follows WHERE user_id=? AND platform=? AND developer=?',[$user,$store['platform'],$store['developer']])->fetchColumn())return;
            if((int)$this->q('SELECT COUNT(*) FROM follows WHERE user_id=?',[$user])->fetchColumn()>=100)throw new InvalidArgumentException('You can follow up to 100 stores.');
            $this->q('INSERT INTO follows(user_id,platform,developer,seed,followed_at) VALUES(?,?,?,?,?)',[$user,$store['platform'],$store['developer'],$store['seed'],$now]);$id=(int)$this->db->lastInsertId();
            // Snapshot only this exact developer. Existing games never become "new" alerts.
            foreach(($this->games)($store) as $game)$this->q('INSERT OR IGNORE INTO seen VALUES(?,?)',[$id,$game['package']]);
        });
    }
    public function unfollow(int $user,int $id):void {$this->q('DELETE FROM follows WHERE user_id=? AND id=?',[$user,$id]);}
    public function refresh(int $user,int $now):void {
        $this->transaction(function()use($user,$now){
            $checked=$this->q('SELECT checked_at FROM inbox_checks WHERE user_id=?',[$user])->fetchColumn();
            if($checked!==false&&$now-(int)$checked<60)return;
            foreach($this->q('SELECT * FROM follows WHERE user_id=?',[$user])->fetchAll() as $store){
                $known=array_fill_keys($this->q('SELECT package FROM seen WHERE follow_id=?',[(int)$store['id']])->fetchAll(PDO::FETCH_COLUMN),true);
                foreach(($this->games)($store) as $game){
                    if(isset($known[$game['package']]))continue;
                    $this->q('INSERT OR IGNORE INTO seen VALUES(?,?)',[(int)$store['id'],$game['package']]);
                    $this->q('INSERT OR IGNORE INTO inbox(user_id,platform,developer,package,title,icon,found_at) VALUES(?,?,?,?,?,?,?)',[$user,$store['platform'],$store['developer'],$game['package'],$game['title']?:$game['package'],$game['icon']??null,$now]);
                }
            }
            $this->q('INSERT INTO inbox_checks VALUES(?,?) ON CONFLICT(user_id) DO UPDATE SET checked_at=excluded.checked_at',[$user,$now]);
        });
    }
    public function mark(int $user,int $id,bool $read,int $now):void {$this->q('UPDATE inbox SET read_at=? WHERE user_id=? AND id=? AND dismissed_at IS NULL',[$read?$now:null,$user,$id]);}
    public function markAll(int $user,int $through,int $now):void {$this->q('UPDATE inbox SET read_at=? WHERE user_id=? AND id<=? AND read_at IS NULL AND dismissed_at IS NULL',[$now,$user,$through]);}
    public function dismiss(int $user,int $id,int $now):void {$this->q('UPDATE inbox SET dismissed_at=? WHERE user_id=? AND id=? AND read_at IS NOT NULL AND dismissed_at IS NULL',[$now,$user,$id]);}
    public function clearRead(int $user,int $through,int $now):void {$this->q('UPDATE inbox SET dismissed_at=? WHERE user_id=? AND id<=? AND read_at IS NOT NULL AND dismissed_at IS NULL',[$now,$user,$through]);}
    public function feed(int $user,bool $unread=false,int $before=0):array {
        $where='user_id=? AND dismissed_at IS NULL';$args=[$user];if($unread)$where.=' AND read_at IS NULL';if($before>0){$where.=' AND id<?';$args[]=$before;}
        $items=$this->q('SELECT * FROM inbox WHERE '.$where.' ORDER BY id DESC LIMIT 31',$args)->fetchAll();$more=count($items)>30;if($more)array_pop($items);
        foreach($items as &$item)unset($item['user_id'],$item['dismissed_at']);unset($item);
        return ['items'=>$items,'next_before'=>$more?(int)end($items)['id']:null,
          'unread'=>(int)$this->q('SELECT COUNT(*) FROM inbox WHERE user_id=? AND read_at IS NULL AND dismissed_at IS NULL',[$user])->fetchColumn(),
          'read_count'=>(int)$this->q('SELECT COUNT(*) FROM inbox WHERE user_id=? AND read_at IS NOT NULL AND dismissed_at IS NULL',[$user])->fetchColumn(),
          'latest_id'=>(int)$this->q('SELECT COALESCE(MAX(id),0) FROM inbox WHERE user_id=? AND dismissed_at IS NULL',[$user])->fetchColumn(),
          'checked_at'=>(int)$this->q('SELECT checked_at FROM inbox_checks WHERE user_id=?',[$user])->fetchColumn(),
          'stores'=>$this->q('SELECT id,platform,developer,seed,followed_at FROM follows WHERE user_id=? ORDER BY developer COLLATE NOCASE',[$user])->fetchAll()];
    }
}

/** Canonical catalog reads; account inbox storage is separate. */
function notifications_resolve(string $package):array {
    if(strlen($package)>250||!preg_match('/^(?:steam:[1-9][0-9]{0,9}|[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+)$/D',$package))throw new InvalidArgumentException('Invalid game.');
    require_once dirname(__DIR__).'/catalog-migration/catalog-reference-read.php';
    $row=v2_reference_card($package);$developer=$row['developer']??null;
    if(!is_string($developer)||trim($developer)==='')throw new InvalidArgumentException('This game has no saved store yet.');
    return ['platform'=>$row['platform'],'developer'=>$developer,'seed'=>$package];
}
function notifications_store_games(array $store):iterable {
    require_once dirname(__DIR__).'/catalog-migration/catalog-reference-read.php';
    yield from v2_reference_store_games($store);
}
