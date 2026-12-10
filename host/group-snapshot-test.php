<?php
declare(strict_types=1);
$root=sys_get_temp_dir().'/group-snapshot-test-'.bin2hex(random_bytes(6));mkdir($root,0700);
// Run the standalone reader in an isolated directory, with deterministic card hydration.
copy(__DIR__.'/group-snapshot.php',$root.'/group-snapshot.php');require $root.'/group-snapshot.php';
function v2_hydrate_cards(array $ids):array{return array_map(fn($id)=>['id'=>$id,'package'=>'game.'.$id],$ids);}
function check($condition,$message){if(!$condition)throw new RuntimeException($message);}
try{
 $params=['platform'=>'all','order'=>'all'];$key=v2_group_snapshot_key('category',$params);$id=str_repeat('a',32);$dir=v2_group_snapshot_root();
 $ids=range(1,205);file_put_contents($dir.'/'.$id.'.ids',pack('V*',...$ids));
 $meta=['id'=>$id,'key'=>$key,'created'=>time(),'games'=>205,'groups'=>[['id'=>'category:61','matching'=>205,'offset'=>0,'name'=>'A']]];
 file_put_contents($dir.'/'.$id.'.json',json_encode($meta));file_put_contents($dir.'/'.$key.'.latest',$id);
 $one=v2_group_snapshot_page(v2_group_snapshot_open('category',$params),'category:61',1);
 $two=v2_group_snapshot_page(v2_group_snapshot_open('category',$params+['_group_snapshot'=>$id]),'category:61',2);
 $last=v2_group_snapshot_page(v2_group_snapshot_open('category',$params+['_group_snapshot'=>$id]),'category:61',999);
 check(array_column($one['games'],'id')===range(1,100),'First page');check(array_column($two['games'],'id')===range(101,200),'Next page');check(array_column($last['games'],'id')===range(201,205)&&$last['page']===3,'Last page clamping');
 $groups=v2_group_snapshot_page(v2_group_snapshot_open('category',$params),'',1);check(array_column($groups['groups'][0]['preview'],'id')===range(1,6),'Preview order');check($groups['games']===205,'Count');
 check(v2_group_snapshot_key('category',$params+['page'=>2,'_group_snapshot'=>$id])===$key,'Paging must not change identity');
 check(isset(v2_group_snapshot_open('category',['platform'=>'mobile','order'=>'all','_group_snapshot'=>$id])['expired']),'Cross-filter rejection');
 try{v2_group_snapshot_open('category',$params+['_group_snapshot'=>'../secret']);throw new RuntimeException('Accepted invalid path');}catch(InvalidArgumentException $expected){}
 $meta['created']=time()-7201;file_put_contents($dir.'/'.$id.'.json',json_encode($meta));check(isset(v2_group_snapshot_open('category',$params+['_group_snapshot'=>$id])['expired']),'Expired view must not silently change results');
 echo "Group snapshot paging, previews, scope and expiry passed\n";
}finally{foreach(glob($root.'/group-snapshots/*')?:[] as $p)unlink($p);@rmdir($root.'/group-snapshots');unlink($root.'/group-snapshot.php');rmdir($root);}
