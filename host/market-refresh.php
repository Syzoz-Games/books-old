<?php
declare(strict_types=1);require_once __DIR__.'/market-write.php';
function v2_parse_market_rating(string $raw,string $package):?float {
 foreach(explode("\n",$raw) as $line){if(!str_starts_with($line,'[['))continue;foreach(json_decode($line,true,128,JSON_THROW_ON_ERROR)??[] as $frame){if(($frame[0]??null)!=='wrb.fr'||($frame[6]??null)!==$package||!is_string($frame[2]??null))continue;$data=json_decode($frame[2],true,128,JSON_THROW_ON_ERROR);if(($data[1][3][12][0][0]??null)===$package)return rating_parse($raw,$package);}}
 throw new RuntimeException('No verified listing in rating response');
}
function v2_fetch_market_observation(string $package):array {
 $markets=rating_markets();$args=[null,null,[[52]],null,null,[[$package,7]]];$body=http_build_query(['f.req'=>json_encode([[['Ws7gDc',json_encode($args),null,$package]]])]);$multi=curl_multi_init();$handles=[];$bodies=[];$rows=[];
 try{foreach($markets as $code=>$name){$bodies[$code]='';$ch=curl_init('https://play.google.com/_/PlayStoreUi/data/batchexecute?rpcids=Ws7gDc&hl=en&gl='.$code.'&rt=c');curl_setopt_array($ch,[CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6,CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],CURLOPT_WRITEFUNCTION=>function($ch,string $chunk)use(&$bodies,$code):int{if(strlen($bodies[$code])+strlen($chunk)>250000)return 0;$bodies[$code].=$chunk;return strlen($chunk);}]);$handles[$code]=$ch;curl_multi_add_handle($multi,$ch);}
 do{$status=curl_multi_exec($multi,$running);if($running&&$status===CURLM_OK&&curl_multi_select($multi,.2)===-1)usleep(10000);}while($running&&$status===CURLM_OK);
 foreach($handles as $code=>$ch){$score=null;$available=false;if(!curl_errno($ch)&&curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200){try{$score=v2_parse_market_rating($bodies[$code],$package);$available=true;}catch(Throwable $e){}}$rows[]=['code'=>$code,'rating'=>$score,'status'=>$available?($score===null?'not_rated':'ok'):'unavailable'];}
 }finally{foreach($handles as $ch){curl_multi_remove_handle($multi,$ch);curl_close($ch);}curl_multi_close($multi);}return ['checked_at'=>time(),'markets'=>$rows];
}
function v2_refresh_market_ratings(string $package,?callable $fetch=null):array {
 if(strlen($package)>250||!preg_match('/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/D',$package))throw new InvalidArgumentException('Invalid package');$d=catalog_v2_db();if($d->inTransaction())throw new LogicException('Network fetch requires no active transaction');$q=$d->prepare("SELECT id FROM games WHERE package=? AND platform='mobile'");$q->execute([$package]);$id=$q->fetchColumn();if($id===false)throw new InvalidArgumentException('Unknown game');$id=(int)$id;
 $fresh=function($a){return $a!==null&&time()-(int)$a['checked_at']<(!empty($a['stale'])||(int)$a['market_count']!==count(rating_markets())?900:21600);};if($fresh(v2_market_ratings($id,$package)))return [];
 $lock='catalog_v2_markets_'.$id;$q=$d->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if(!(int)$q->fetchColumn())return ['refreshing'=>true,'stale'=>true];
 try{if($fresh(v2_market_ratings($id,$package)))return [];v2_save_market_observation($package,($fetch??'v2_fetch_market_observation')($package));return [];}finally{$q=$d->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}
