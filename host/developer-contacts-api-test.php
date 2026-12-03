<?php
declare(strict_types=1);
// Real canonical reader/writer against an isolated SQLite fixture, with network/cache stubs.
$argv[1]='--sqlite';require __DIR__.'/play-contacts-test.php';
function catalog_v2_db():PDO {global $db;return $db;}
function v2_atomic(PDO $db,callable $fn):mixed {$db->beginTransaction();try{$result=$fn();$db->commit();return $result;}catch(Throwable $error){$db->rollBack();throw $error;}}
$fetches=0;$cachedMarkers=[];$response=['status'=>503,'body'=>''];$duringFetch=null;
function ads_fetch(string $url,string $post):array {global $fetches,$response,$duringFetch;$fetches++;if($duringFetch!==null){$fn=$duringFetch;$duringFetch=null;$fn();}return $response;}
function ads_cached(string $key,int $ttl,callable $fn):array {global $cachedMarkers;$result=$fn();$cachedMarkers[]=$result;return $result;}
$source=file_get_contents(__DIR__.'/site/developer-info-lib.php');$start=strpos($source,'function developer_public_info(');eval(substr($source,$start));
$package='com.fixture.contacts';$fresh=developer_public_info($package);contact_check($fetches===0&&$fresh['phone']==='+44 123','Fresh canonical data should avoid network');
$db->exec('UPDATE play_details SET contacts_checked_at='.($now-90000).' WHERE game_id=1');
$stale=developer_public_info($package);contact_check($fetches===1&&$stale['phone']==='+44 123'&&$stale['stale'],'Failed refresh erased saved contacts');
function contact_response(mixed $raw):array {$data=[null,[null,null,[['70'=>$raw]],[12=>[['com.fixture.contacts']]]]];$row=['wrb.fr','Ws7gDc',json_encode($data),null,null,null,'com.fixture.contacts'];return ['status'=>200,'body'=>json_encode([$row])];}
$response=contact_response(null);$missing=developer_public_info($package);contact_check($missing['phone']==='+44 123'&&$missing['stale'],'Missing source contacts erased saved values');
$response=contact_response([]);$cleared=developer_public_info($package);contact_check($cleared['phone']===null&&$cleared['support_email']===null&&!$cleared['stale'],'Recognized empty source did not clear contacts');
$db->exec('UPDATE play_details SET contacts_checked_at='.($now-90000).' WHERE game_id=1');
$duringFetch=static function()use($db,$contact):void{$db->beginTransaction();v2_save_play_contacts($db,1,$contact,time()+1);$db->commit();};
$response=contact_response([]);$raced=developer_public_info($package);contact_check($raced['phone']==='+44 123','Slow site response overwrote newer worker contacts');
foreach($cachedMarkers as $marker)contact_check(array_keys($marker)===['status'],'Provider cache duplicated canonical contacts');
// Programming faults should surface rather than be mislabeled as a source failure.
$db->exec('UPDATE play_details SET contacts_checked_at='.($now-90000).' WHERE game_id=1');$duringFetch=static function():void{throw new LogicException('fixture programming fault');};
try{developer_public_info($package);throw new RuntimeException('Programming fault swallowed');}catch(LogicException $expected){}
echo json_encode(['ok'=>true,'fresh_no_fetch'=>true,'failed_fetch_preserves'=>true,'absent_preserves'=>true,'empty_clears'=>true,'concurrent_worker_wins'=>true,'status_only_cache'=>true,'programming_fault_surfaces'=>true]),PHP_EOL;
