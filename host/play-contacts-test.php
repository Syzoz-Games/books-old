<?php
declare(strict_types=1);
require __DIR__.'/play-contacts.php';
// SQLite rewrites only MySQL locking/INSERT spelling for local value-semantics tests.
// Without --sqlite, use connection-local temporary shadows against the real host engine.
if(($argv[1]??'')==='--sqlite'){
 class ContactsTestPDO extends PDO {public function prepare(string $query,array $options=[]):PDOStatement|false{return parent::prepare(str_replace([' FOR UPDATE','INSERT IGNORE'],['','INSERT OR IGNORE'],$query),$options);}}
 $db=new ContactsTestPDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
}else{require __DIR__.'/bootstrap.php';$db=catalog_v2_db();$db->exec('SET SESSION default_storage_engine=InnoDB');}
$db->exec('CREATE TEMPORARY TABLE games(id INT PRIMARY KEY,package VARCHAR(250),platform VARCHAR(16),developer VARCHAR(255),availability VARCHAR(16),catalog_checked_at BIGINT)');
$db->exec('CREATE TEMPORARY TABLE play_details(game_id INT PRIMARY KEY,publisher_url TEXT,listing_only INT DEFAULT 0,website TEXT,support_email TEXT,developer_email TEXT,phone TEXT,address TEXT,contacts_checked_at BIGINT NULL)');
$db->exec('CREATE TEMPORARY TABLE store_details(game_id INT,checked_at BIGINT)');
$db->exec('CREATE TEMPORARY TABLE game_details(game_id INT,description TEXT)');
$now=time();$db->exec("INSERT INTO games VALUES(1,'com.fixture.contacts','mobile','Canonical developer','live',".($now+100)."),(2,'com.fixture.other','mobile','Canonical developer','removed',".($now+100).")");
$db->exec("INSERT INTO play_details(game_id,publisher_url) VALUES(1,'https://play.google.com/store/apps/dev?id=123')");
$db->exec("INSERT INTO store_details VALUES(1,".($now+100).")");$db->exec("INSERT INTO game_details VALUES(1,'Description remains owned by the site')");
function contact_check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
$contact=['website'=>'https://example.com','support_email'=>'support@example.com','developer_email'=>'legal@example.com','phone'=>'+44 123','address'=>'United Kingdom'];
contact_check(v2_read_play_contacts($db,'com.fixture.contacts')===null,'Unobserved contacts became Individual');
$db->beginTransaction();contact_check(v2_save_play_contacts($db,1,$contact,$now-100),'Initial write');$db->commit();
$first=v2_read_play_contacts($db,'com.fixture.contacts');contact_check($first['support_email']!==$first['developer_email']&&$first['account_type']==='Organization'&&$first['account_type_inferred'],'Separate contacts/inference');
$empty=array_fill_keys(v2_play_contact_fields(),null);$db->beginTransaction();contact_check(v2_save_play_contacts($db,1,$empty,$now-90),'Explicit clear');contact_check(!v2_save_play_contacts($db,1,$contact,$now-95),'Old site observation overwrote worker');contact_check(!v2_save_play_contacts($db,1,$contact,$now-90),'Equal observation overwrote saved value');$db->commit();
$cleared=v2_read_play_contacts($db,'com.fixture.contacts');contact_check($cleared['website']===null&&$cleared['phone']===null&&$cleared['account_type']==='Individual','Explicit nullable clear');
contact_check(v2_play_contacts_from_field(null)===null,'Missing whole projection must preserve');contact_check(v2_play_contacts_from_field([])===$empty,'Empty observed projection must clear');
$db->beginTransaction();contact_check(v2_save_play_contacts($db,1,$contact,$now-80),'Newer site observation blocked by general/description clock');$db->commit();
$db->exec("UPDATE games SET developer='Renamed developer',availability='removed' WHERE id=1");$db->exec("UPDATE play_details SET publisher_url='https://play.google.com/store/apps/dev?id=456' WHERE game_id=1");
$renamed=v2_read_play_contacts($db,'com.fixture.contacts');contact_check($renamed['name']==='Renamed developer'&&str_ends_with($renamed['publisher_url'],'456')&&$renamed['phone']==='+44 123','Canonical identity/removed retention');
$other=$contact;$other['support_email']='other-app@example.com';$db->beginTransaction();v2_save_play_contacts($db,2,$other,$now-70);$db->commit();contact_check(v2_read_play_contacts($db,'com.fixture.other')['support_email']==='other-app@example.com','App-specific support merged by developer name');
$db->beginTransaction();v2_save_play_contacts($db,1,$empty,$now-60);$db->rollBack();contact_check(v2_read_play_contacts($db,'com.fixture.contacts')['phone']==='+44 123','Rollback failed');
foreach([[],['website'=>'https://example.com'],array_merge($contact,['account_type'=>'Organization']),array_merge($contact,['website'=>'javascript:alert(1)']),array_merge($contact,['support_email'=>'invalid'])] as $bad){try{v2_validate_play_contacts($bad);throw new LogicException('Invalid contacts accepted');}catch(InvalidArgumentException $expected){}}
contact_check((int)$db->query('SELECT checked_at FROM store_details WHERE game_id=1')->fetchColumn()===$now+100&&$db->query('SELECT description FROM game_details WHERE game_id=1')->fetchColumn()==='Description remains owned by the site','Description modified');
$mixedScheme=$contact;$mixedScheme['website']='Https://example.com';contact_check(v2_validate_play_contacts($mixedScheme)['website']==='Https://example.com','Valid mixed-case scheme rejected');
foreach(['a@example.123','a@example.1ab'] as $badEmail){$optional=['contacts'=>array_merge($contact,['support_email'=>$badEmail]),'package'=>'com.fixture.contacts'];contact_check(v2_prepare_optional_play_contacts($optional)===1&&!array_key_exists('contacts',$optional)&&isset($optional['package']),'Invalid optional email must defer contacts only');}
$explicit=['contacts'=>$empty];contact_check(v2_prepare_optional_play_contacts($explicit)===0&&$explicit['contacts']===$empty,'Explicit valid empty contacts must not defer');
echo json_encode(['ok'=>true,'independent_clock'=>true,'stale_equal_rejected'=>true,'clear_vs_missing'=>true,'app_scoped_contacts'=>true,'canonical_identity'=>true,'removed_retention'=>true,'description_unchanged'=>true,'rollback'=>true,'temporary_tables_only'=>true]),PHP_EOL;
