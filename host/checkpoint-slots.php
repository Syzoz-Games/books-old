<?php
declare(strict_types=1);
/** Never wait in PHP for a writer slot. Busy clients back off on GitHub. */
function checkpoint_acquire_slot(string $directory,int $limit=8):mixed {
 if($limit<1||$limit>8)throw new InvalidArgumentException('Invalid checkpoint capacity');
 for($i=0;$i<$limit;$i++){
  $handle=fopen($directory.'/checkpoint-slot-'.$i.'.lock','c');
  if($handle===false)throw new RuntimeException('Checkpoint capacity unavailable');
  if(flock($handle,LOCK_EX|LOCK_NB))return $handle;
  fclose($handle);
 }
 return null;
}
function checkpoint_release_slot(mixed $handle):void {if(is_resource($handle)){flock($handle,LOCK_UN);fclose($handle);}}
