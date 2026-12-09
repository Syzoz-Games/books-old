<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/artifact-receipts.php';
function receipt_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function receipt_fails(callable $call,string $why):void{
    try{$call();}catch(InvalidArgumentException|RuntimeException|LogicException $error){return;}
    throw new LogicException($why);
}
// Connection-local fixture: no production bootstrap, credentials or network.
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE pipeline_control(id INT PRIMARY KEY,active_cycle INT,paused INT);
CREATE TABLE pipeline_cycles(id INT PRIMARY KEY,state TEXT);
CREATE TABLE pipeline_artifact_slots(cycle_id INT,provider TEXT,slot INT,artifact_id INT NULL,result_hash TEXT NULL,state TEXT DEFAULT 'pending',applied_seq INT DEFAULT 0,updated_at INT,PRIMARY KEY(cycle_id,provider,slot));
INSERT INTO pipeline_control VALUES(1,56,0); INSERT INTO pipeline_cycles VALUES(56,'play'),(57,'play');
INSERT INTO pipeline_artifact_slots(cycle_id,provider,slot,updated_at) VALUES(56,'google_play',0,1),(56,'google_play',1,1),(56,'google_play',2,1),(57,'google_play',0,1);");
pipeline_artifact_receipt_schema($db);
$read=static function(int $slot)use($db):array{$q=$db->prepare("SELECT * FROM pipeline_artifact_slots WHERE cycle_id=56 AND provider='google_play' AND slot=?");$q->execute([$slot]);return $q->fetch(PDO::FETCH_ASSOC);};
$scan=static fn(array $items,int $at)=>pipeline_artifact_record_scan($db,56,'google_play',$items,$at);
$scan([['slot'=>2,'artifact_id'=>102],['slot'=>0,'artifact_id'=>101]],1000);
receipt_check((int)$read(2)['admission_seq']===1&&(int)$read(0)['admission_seq']===2,'Publication order was replaced by slot order');
$scan([['slot'=>0,'artifact_id'=>103],['slot'=>1,'artifact_id'=>104]],1001);
receipt_check((int)$read(0)['admission_seq']===2&&(int)$read(0)['received_at']===1000&&(int)$read(0)['artifact_id']===103,'Replacement upload lost first admission');
receipt_check((int)$read(1)['admission_seq']===3,'New upload did not append to queue');
$db->exec("UPDATE pipeline_artifact_slots SET result_hash='immutable',state='applying',applied_seq=9 WHERE cycle_id=56 AND slot=0");
$scan([['slot'=>0,'artifact_id'=>105]],1002);
receipt_check((int)$read(0)['artifact_id']===103&&$read(0)['result_hash']==='immutable'&&$read(0)['state']==='applying'&&(int)$read(0)['applied_seq']===9,'Scan replaced an active result');
$scan([],1003);
receipt_check((int)$read(2)['artifact_id']===102,'Absent upload erased received evidence');
receipt_check((int)$db->query('SELECT checked_at FROM pipeline_artifact_observations')->fetchColumn()===1003,'Empty complete scan missing marker');
receipt_check($scan([['slot'=>1,'artifact_id'=>200]],999)['state']==='stale'&&(int)$read(1)['artifact_id']===104,'Stale scan mutated receipts');
foreach([
 [['slot'=>1,'artifact_id'=>0]], [['slot'=>60,'artifact_id'=>300]], [['slot'=>1,'artifact_id'=>true]],
 [['slot'=>1,'artifact_id'=>300],['slot'=>1,'artifact_id'=>301]],
 [['slot'=>1,'artifact_id'=>300],['slot'=>2,'artifact_id'=>300]], [['slot'=>3,'artifact_id'=>300]]
] as $bad)receipt_fails(static fn()=>$scan($bad,1004),'Invalid artifact scan accepted');
receipt_fails(static fn()=>pipeline_artifact_record_scan($db,57,'google_play',[],1004),'Other cycle accepted');
receipt_fails(static fn()=>pipeline_artifact_record_scan($db,56,'steam',[],1004),'Wrong active provider accepted');
receipt_check($db->query('SELECT artifact_id FROM pipeline_artifact_slots WHERE cycle_id=57')->fetchColumn()===null,'Another cycle changed');
// Inject a failure after one UPDATE: both receipt changes and marker must roll back.
$before=$read(1);$db->exec("CREATE TRIGGER fail_second BEFORE UPDATE ON pipeline_artifact_slots WHEN NEW.slot=2 BEGIN SELECT RAISE(ABORT,'injected second write failure'); END;");
receipt_fails(static fn()=>$scan([['slot'=>1,'artifact_id'=>400],['slot'=>2,'artifact_id'=>401]],1005),'Injected failure was ignored');
receipt_check($read(1)===$before&&(int)$db->query('SELECT checked_at FROM pipeline_artifact_observations')->fetchColumn()===1003,'Partial receipt scan committed');
$db->exec('DROP TRIGGER fail_second');
$db->beginTransaction();receipt_fails(static fn()=>$scan([],1006),'Scan joined a foreign transaction');$db->rollBack();
$uninitialized=new PDO('sqlite::memory:');$uninitialized->beginTransaction();
receipt_fails(static fn()=>pipeline_artifact_receipt_schema($uninitialized),'DDL initialization accepted active transaction');
receipt_check($uninitialized->inTransaction(),'Schema initialization committed a caller transaction');$uninitialized->rollBack();
echo "Artifact receipts: atomic scan, immutable admission, pinned result, empty/stale scans, validation and cycle isolation passed\n";
