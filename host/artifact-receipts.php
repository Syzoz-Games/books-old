<?php
declare(strict_types=1);

/** Called by the CLI controller after pipeline_artifact_schema, never in a transaction. */
function pipeline_artifact_receipt_schema(PDO $db):void {
    static $ready=null;
    if($ready===null)$ready=new WeakMap();
    if(isset($ready[$db]))return;
    if($db->inTransaction())throw new LogicException('Initialize artifact receipts before starting a transaction');
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $db->exec('CREATE TABLE IF NOT EXISTS pipeline_artifact_observations (cycle_id BIGINT NOT NULL,provider VARCHAR(16) NOT NULL,checked_at BIGINT NOT NULL,PRIMARY KEY(cycle_id,provider))'.($mysql?' ENGINE=InnoDB':''));
    $columns=[];
    foreach($db->query($mysql?'SHOW COLUMNS FROM pipeline_artifact_slots':'PRAGMA table_info(pipeline_artifact_slots)')->fetchAll(PDO::FETCH_ASSOC) as $row)$columns[]=$row[$mysql?'Field':'name'];
    if(!$columns)throw new LogicException('Initialize artifact slots before receipts');
    foreach(['received_at','admission_seq'] as $column)if(!in_array($column,$columns,true))$db->exec('ALTER TABLE pipeline_artifact_slots ADD COLUMN '.$column.' BIGINT NULL');
    $ready[$db]=true;
}

/** Record one COMPLETE authorized GitHub listing, ordered by first publication.
 * The caller verifies run/source ownership before providing [{slot,artifact_id}].
 * Absence from a later listing never erases an admitted result. Receipt evidence
 * and the scan timestamp commit together; collected data and cursors are untouched.
 */
function pipeline_artifact_record_scan(PDO $db,int $cycle,string $provider,array $artifacts,int $checkedAt):array {
    if($cycle<1||!in_array($provider,['google_play','steam'],true)||$checkedAt<1||$checkedAt>time()+300||!array_is_list($artifacts)||count($artifacts)>($provider==='steam'?61:60))throw new InvalidArgumentException('Invalid artifact scan');
    $seen=[];$ids=[];
    foreach($artifacts as $item){
        if(!is_array($item)||count($item)!==2||!is_int($item['slot']??null)||$item['slot']<0||$item['slot']>($provider==='steam'?60:59)||!is_int($item['artifact_id']??null)||$item['artifact_id']<1||isset($seen[$item['slot']])||isset($ids[$item['artifact_id']]))throw new InvalidArgumentException('Invalid artifact receipt');
        $seen[$item['slot']]=true;$ids[$item['artifact_id']]=true;
    }
    if($db->inTransaction())throw new LogicException('Artifact scan requires its own transaction');
    $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $db->beginTransaction();
    try{
        $control=$db->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1'.$lock)->fetch(PDO::FETCH_ASSOC);
        if(!$control||(int)$control['active_cycle']!==$cycle||(int)$control['paused']!==0)throw new RuntimeException('Artifact scan cycle is not active');
        $q=$db->prepare('SELECT state FROM pipeline_cycles WHERE id=?');$q->execute([$cycle]);
        if($q->fetchColumn()!==($provider==='steam'?'steam':'play'))throw new RuntimeException('Artifact scan provider is not active');
        $q=$db->prepare('SELECT checked_at FROM pipeline_artifact_observations WHERE cycle_id=? AND provider=?');$q->execute([$cycle,$provider]);$prior=$q->fetchColumn();
        if($prior!==false&&(int)$prior>$checkedAt){$db->commit();return ['state'=>'stale','checked_at'=>(int)$prior];}
        $q=$db->prepare('SELECT slot,artifact_id,result_hash,received_at,admission_seq FROM pipeline_artifact_slots WHERE cycle_id=? AND provider=? ORDER BY slot'.$lock);$q->execute([$cycle,$provider]);
        $slots=[];$next=0;
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$slots[(int)$row['slot']]=$row;$next=max($next,(int)($row['admission_seq']??0));}
        foreach($artifacts as $item)if(!isset($slots[$item['slot']]))throw new RuntimeException('Unassigned artifact result');
        $update=$db->prepare('UPDATE pipeline_artifact_slots SET artifact_id=?,received_at=?,admission_seq=?,updated_at=? WHERE cycle_id=? AND provider=? AND slot=?');
        $admitted=0;
        foreach($artifacts as $item){
            $row=$slots[$item['slot']];$first=$row['received_at']===null;$sequence=$row['admission_seq']===null?++$next:(int)$row['admission_seq'];
            // Once application pins a result, a newer upload cannot replace
            // its receipt identity. The importer separately verifies payload hash.
            $artifact=$row['result_hash']!==null&&$row['artifact_id']!==null?(int)$row['artifact_id']:$item['artifact_id'];
            $received=$first?$checkedAt:(int)$row['received_at'];
            if($first||$row['admission_seq']===null||$row['artifact_id']===null||(int)$row['artifact_id']!==$artifact){
                $update->execute([$artifact,$received,$sequence,$checkedAt,$cycle,$provider,$item['slot']]);
                if($first)$admitted++;
            }
        }
        if($prior===false)$db->prepare('INSERT INTO pipeline_artifact_observations(cycle_id,provider,checked_at) VALUES(?,?,?)')->execute([$cycle,$provider,$checkedAt]);
        else $db->prepare('UPDATE pipeline_artifact_observations SET checked_at=? WHERE cycle_id=? AND provider=?')->execute([$checkedAt,$cycle,$provider]);
        $db->commit();return ['state'=>'observed','checked_at'=>$checkedAt,'newly_admitted'=>$admitted,'observed_results'=>count($artifacts)];
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
}
