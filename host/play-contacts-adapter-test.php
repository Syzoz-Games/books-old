<?php
declare(strict_types=1);
// Execute the actual batch adapter with minimal core stubs and real contact persistence.
require __DIR__.'/developer-contacts-api-test.php';
$db->exec('ALTER TABLE store_details ADD COLUMN source TEXT');$db->exec("UPDATE store_details SET source='play'");
$db->exec('CREATE TEMPORARY TABLE game_categories(game_id INT,category TEXT)');
function github_metadata_package(string $p):bool{return $p==='com.fixture.contacts';}
function github_metadata_detail(array $m,string $p):void{}
function v2_validate_catalog_record(array $r):void{}
function v2_validate_market_rows(array $r,bool $worker):void{}
function v2_upsert_rows(PDO $db,string $table,array $columns,array $rows):void{}
function v2_upsert_catalog_record(array $r):array{catalog_v2_db()->prepare('UPDATE games SET developer=? WHERE id=1')->execute([$r['fields']['developer']]);return ['id'=>1,'created'=>false,'applied'=>true];}
function v2_resolve_play_release(PDO $db,int $id,?int $update=null):bool{return false;}
function v2_update_play_metrics(int $id,array $p):array{return ['applied'=>[]];}
$source=file_get_contents(__DIR__.'/play-worker-patch.php');eval(substr($source,strpos($source,'function v2_validate_play_worker_patch(')));
$source=file_get_contents(__DIR__.'/play-catalog-write.php');eval(substr($source,strpos($source,'function v2_apply_play_catalog_batch(')));
$before=v2_read_play_contacts($db,'com.fixture.contacts');$invalid=$contact;$invalid['support_email']='a@example.123';
$record=['metadata'=>['title'=>'Verified core','developer'=>'Updated by valid core'],'play'=>['package'=>'com.fixture.contacts','checked_at'=>time(),'contacts'=>$invalid],'categories'=>['GAME_PUZZLE']];
$result=v2_apply_play_catalog_batch(['com.fixture.contacts'=>$record],null,true);
contact_check($result['contacts_deferred']===1&&$result['metadata_updated']===1,'Malformed optional contacts rejected core or missing receipt');
$after=v2_read_play_contacts($db,'com.fixture.contacts');contact_check($after['support_email']===$before['support_email']&&$after['phone']===$before['phone']&&$after['checked_at']===$before['checked_at'],'Deferred contacts overwrote prior values/clock');
contact_check($after['name']==='Updated by valid core','Core did not commit');
echo json_encode(['ok'=>true,'actual_batch_adapter'=>true,'core_committed'=>true,'contacts_preserved'=>true,'contacts_deferred_receipt'=>1]),PHP_EOL;
