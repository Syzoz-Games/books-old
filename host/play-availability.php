<?php
declare(strict_types=1);
/** Validate GitHub evidence; this file performs no provider requests. */
function v2_play_country_evidence(string $package,array $record):?array {
 $e=$record['country_availability']??null;$removed=($record['availability']??null)==='removed';
 if($e===null){if($removed||isset($record['storefront'])||isset($record['install_storefront'])||isset($record['install_checked_at']))throw new InvalidArgumentException('Missing storefront evidence');return null;}
 $config=json_decode(file_get_contents(__DIR__.'/play-release-regions.json'),true,512,JSON_THROW_ON_ERROR);
 if(!is_array($e)||($e['schema']??null)!==1||($e['package']??null)!==$package||($e['version']??null)!==$config['source_version']||!is_array($e['markets']??null)||!$e['markets'])throw new InvalidArgumentException('Invalid storefront evidence');
 if(isset($e['scope'])&&$e['scope']!=='US')throw new InvalidArgumentException('Invalid availability scope');
 $required=($e['scope']??null)==='US'?['US']:array_values(array_unique(array_merge(['US','GB','IN','BR','DE','JP','KR','ID','CA','AU'],$config['regions'])));
 $listingAt=$record['play']['checked_at']??null;
 $installAt=$record['install_checked_at']??$listingAt;
 if(isset($record['install_storefront'])&&(!is_int($installAt)||$installAt<(int)$listingAt||$installAt<1||$installAt>time()+300||!in_array($record['install_storefront'],$required,true)))throw new InvalidArgumentException('Invalid install storefront');
 $at=$removed?($record['checked_at']??null):max((int)$listingAt,(int)$installAt);
 if(!is_int($at)||$at<1||$at>time()+300)throw new InvalidArgumentException('Invalid storefront timestamp');
 foreach($e['markets'] as $code=>$r){if(!in_array($code,$required,true)||!is_array($r)||!in_array($r['state']??null,['live','not_found'],true)||!is_int($r['checked_at']??null)||$r['checked_at']>$at||$r['checked_at']<$at-86400)throw new InvalidArgumentException('Invalid country observation');if($removed&&$r['state']!=='not_found')throw new InvalidArgumentException('Live country prevents removal');}
 if($removed){$codes=array_keys($e['markets']);sort($codes);sort($required);if($codes!==$required||($record['evidence']??null)!=='play_rpc_not_found')throw new InvalidArgumentException('Incomplete removal coverage');}
 else{$market=$record['storefront']??'US';if(($e['markets'][$market]['state']??null)!=='live'||$e['markets'][$market]['checked_at']!==$listingAt)throw new InvalidArgumentException('Listing storefront mismatch');}
 if(isset($record['install_storefront'])&&(($e['markets'][$record['install_storefront']]['state']??null)!=='live'||$e['markets'][$record['install_storefront']]['checked_at']!==$installAt))throw new InvalidArgumentException('Missing install country evidence');
 return $e;
}
