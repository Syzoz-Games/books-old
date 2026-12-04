<?php
declare(strict_types=1);require __DIR__.'/checkpoint-slots.php';
$dir=sys_get_temp_dir().'/checkpoint-slots-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);$slots=[];
try{
 for($i=0;$i<8;$i++){$s=checkpoint_acquire_slot($dir);if(!is_resource($s))throw new RuntimeException('Capacity too small');$slots[]=$s;}
 if(checkpoint_acquire_slot($dir)!==null)throw new RuntimeException('Capacity exceeded');
 checkpoint_release_slot(array_pop($slots));$s=checkpoint_acquire_slot($dir);if(!is_resource($s))throw new RuntimeException('Released slot leaked');$slots[]=$s;
 echo "PASS: 8 admitted, 9th refused immediately, released slot reusable\n";
}finally{foreach($slots as $s)checkpoint_release_slot($s);foreach(glob($dir.'/*') as $p)unlink($p);rmdir($dir);}
