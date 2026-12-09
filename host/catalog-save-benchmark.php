<?php
declare(strict_types=1);
// Rollback-only benchmark; never run against the production database.
require __DIR__.'/play-catalog-write.php';
$d=catalog_v2_db();
if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
$prefix='com.savebench.g'.bin2hex(random_bytes(6));$now=time()-1000;$records=[];
for($i=0;$i<50;$i++){
 $p=$prefix.'.g'.$i;
 $records[$p]=['metadata'=>['package_name'=>$p,'title'=>'Save benchmark '.$i,'version_name'=>'1.0','developer'=>'Benchmark'],
  'categories'=>['GAME_PUZZLE'],'commerce'=>['is_free'=>true,'ads_supported'=>false,'iap'=>false],
  'play'=>['package'=>$p,'checked_at'=>$now,'install_count'=>1000+$i,'rating'=>4.2,'rating_count'=>100,
   'screenshots'=>['https://example.com/a.png','https://example.com/b.png','https://example.com/c.png'],
   'video'=>null,'contacts'=>['website'=>'https://example.com','support_email'=>null,'developer_email'=>null,'phone'=>null,'address'=>null]]];
}
$d->beginTransaction();
try{
 v2_apply_play_catalog_batch($records,null,true);
 $q=$d->prepare('SELECT id FROM games WHERE package LIKE ? ORDER BY id');$q->execute([$prefix.'.%']);$ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
 if(count($ids)!==50)throw new LogicException('Fixture identities missing');
 $read=static function()use($d,$ids):array{return $d->query('SELECT * FROM play_details WHERE game_id IN ('.implode(',',$ids).') ORDER BY game_id')->fetchAll(PDO::FETCH_ASSOC);};
 $items=[];foreach($ids as $i=>$id)$items[]=['id'=>$id,'checked_at'=>$now+($i%3===0?10:($i%3===1?0:-1)),'contacts'=>['website'=>null,'support_email'=>'test@example.com','developer_email'=>null,'phone'=>null,'address'=>null]];
 $d->exec('SAVEPOINT contacts_parity');$single=0;foreach($items as $item)$single+=(int)v2_save_play_contacts($d,$item['id'],$item['contacts'],$item['checked_at']);$expected=$read();
 $d->exec('ROLLBACK TO SAVEPOINT contacts_parity');$batched=v2_save_play_contacts_batch($d,$items);
 if($single!==17||$batched!==$single||$read()!==$expected)throw new LogicException('Contact batch changed canonical results');
 $d->exec('ROLLBACK TO SAVEPOINT contacts_parity');$d->exec('RELEASE SAVEPOINT contacts_parity');
 $runs=[];
 for($n=1;$n<=3;$n++){
  foreach($records as &$r){$r['play']['checked_at']=$now+$n;$r['play']['install_count']++;}unset($r);
  $start=hrtime(true);$out=v2_apply_play_catalog_batch($records,null,true);
  $runs[]=['ms'=>round((hrtime(true)-$start)/1e6,2),'metadata_updated'=>$out['metadata_updated'],'history_saved'=>$out['history']['saved_games']];
  if($out['metadata_updated']!==50||$out['history']['saved_games']!==50)throw new LogicException('Incomplete benchmark updates');
  if(!$d->inTransaction())throw new LogicException('Benchmark transaction was lost');
 }
 echo json_encode(['games'=>50,'runs'=>$runs,'contact_parity'=>true,'stale_equal_new_null'=>true,'rollback_only'=>true]),PHP_EOL;
}finally{if($d->inTransaction())$d->rollBack();}
