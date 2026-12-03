<?php
declare(strict_types=1);
/** Shared with cycle start: a collection cannot begin during ordinary maintenance. */
function v2_maintenance_lock(?string $path=null) {
 $lock=fopen($path??__DIR__.'/catalog-maintenance.lock','c');if($lock===false)throw new RuntimeException('Maintenance lock unavailable');
 if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return null;}return $lock;
}
function v2_maintenance_unlock($lock):void {flock($lock,LOCK_UN);fclose($lock);}
/** A paused but still active cycle also retains ownership of indexing. */
function v2_maintenance_active_cycle(PDO $d):?int {
 $r=$d->query('SELECT active_cycle FROM pipeline_control WHERE id=1')->fetch(PDO::FETCH_ASSOC);
 if(!$r)throw new RuntimeException('Pipeline control is missing');return $r['active_cycle']===null?null:(int)$r['active_cycle'];
}
