<?php
declare(strict_types=1);
require_once __DIR__.'/ad-networks-lib.php';
require_once dirname(__DIR__,2).'/catalog-migration/bootstrap.php';
require_once dirname(__DIR__,2).'/catalog-migration/transactions.php';
require_once dirname(__DIR__,2).'/catalog-migration/play-contacts.php';

/** One canonical contact row; the short provider-cache marker is only retry throttling. */
function developer_public_info(string $package):array {
 $db=catalog_v2_db();$saved=v2_read_play_contacts($db,$package);
 if($saved!==null&&time()-$saved['checked_at']<86400)return $saved;
 $refresh=ads_cached('developer-info-refresh-v3:'.$package,300,static function()use($db,$package):array{
  try{
   $observed=time();$args=[null,null,[[69,70]],null,null,[[$package,7]]];
   $post=http_build_query(['f.req'=>json_encode([[['Ws7gDc',json_encode($args,JSON_THROW_ON_ERROR),null,$package]]],JSON_THROW_ON_ERROR)]);
   $response=ads_fetch('https://play.google.com/_/PlayStoreUi/data/batchexecute?rpcids=Ws7gDc&hl=en&gl=US&rt=c',$post);
   if($response['status']!==200)throw new RuntimeException('Contact source unavailable');$data=null;
   foreach(explode("\n",$response['body']) as $line){if(!str_starts_with($line,'[['))continue;foreach(json_decode($line,true,512,JSON_THROW_ON_ERROR) as $row)if(($row[0]??null)==='wrb.fr'&&($row[1]??null)==='Ws7gDc'&&($row[6]??null)===$package&&is_string($row[2]??null)){if($data!==null)throw new RuntimeException('Duplicate contact response');$data=json_decode($row[2],true,512,JSON_THROW_ON_ERROR);}}
   if(($data[1][3]['12'][0][0]??null)!==$package)throw new RuntimeException('Unverified contact listing');
   $values=$data[1][2]??null;if(!is_array($values)||!array_is_list($values))throw new RuntimeException('Invalid contact projection');$tail=$values?end($values):null;
   $raw=$values[69]??null;if($raw===null||(is_array($raw)&&!array_is_list($raw)))$raw=is_array($tail)?($tail['70']??null):null;
   $contacts=v2_play_contacts_from_field($raw);if($contacts===null)throw new RuntimeException('Missing contact observation');
   v2_atomic($db,static function()use($db,$package,$contacts,$observed):void{
    $query=$db->prepare("SELECT id FROM games WHERE package=? AND platform='mobile' FOR UPDATE");$query->execute([$package]);$id=$query->fetchColumn();if($id===false)throw new InvalidArgumentException('Unknown mobile game');v2_save_play_contacts($db,(int)$id,$contacts,$observed);
   });
   return ['status'=>'ok'];
  }catch(RuntimeException|InvalidArgumentException|JsonException $error){error_log('Developer contacts refresh: '.get_class($error));return ['status'=>'unknown'];}
 });
 $saved=v2_read_play_contacts($db,$package);
 if($saved!==null){$saved['stale']=time()-$saved['checked_at']>=86400;if(($refresh['status']??null)==='pending')$saved['refresh_pending']=true;return $saved;}
 return ($refresh['status']??null)==='pending'?['status'=>'pending','message'=>'This developer is being checked. Try again shortly.']:['status'=>'unknown','message'=>'Developer information is temporarily unavailable.'];
}
