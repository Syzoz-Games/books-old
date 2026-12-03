<?php
declare(strict_types=1);require __DIR__.'/maintenance-gate.php';
function gate_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
class GateStatement extends PDOStatement {
 public function __construct(private mixed $row){}
 public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return $this->row;}
}
class GateDatabase extends PDO {
 public function __construct(private mixed $row){}
 public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs):PDOStatement|false{
  gate_check($query==='SELECT active_cycle FROM pipeline_control WHERE id=1','Unexpected maintenance query');return new GateStatement($this->row);
 }
}
gate_check(v2_maintenance_active_cycle(new GateDatabase(['active_cycle'=>null]))===null,'Idle maintenance blocked');
gate_check(v2_maintenance_active_cycle(new GateDatabase(['active_cycle'=>'42']))===42,'Active cycle not deferred');
$failed=false;try{v2_maintenance_active_cycle(new GateDatabase(false));}catch(RuntimeException $e){$failed=true;}gate_check($failed,'Missing control did not fail closed');
$file=tempnam(sys_get_temp_dir(),'catalog-lock-test-');$lock=v2_maintenance_lock($file);gate_check(is_resource($lock),'Could not acquire isolated lock');
try{
 $code='require $argv[2];$lock=v2_maintenance_lock($argv[1]);echo $lock===null?"busy":"acquired";if($lock!==null)v2_maintenance_unlock($lock);';
 $process=proc_open([PHP_BINARY,'-r',$code,$file,__DIR__.'/maintenance-gate.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Cannot start lock test');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);gate_check(proc_close($process)===0&&$out==='busy','Concurrent maintenance/start lock failed: '.$err);
}finally{v2_maintenance_unlock($lock);}
$again=v2_maintenance_lock($file);gate_check(is_resource($again),'Released lock remained busy');v2_maintenance_unlock($again);unlink($file);
echo json_encode(['ok'=>true,'idle_allowed'=>true,'active_cycle_deferred'=>true,'missing_control_fails_closed'=>true,'cross_process_exclusion'=>true,'lock_released'=>true]),PHP_EOL;
