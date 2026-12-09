<?php
declare(strict_types=1);
/** Match actual saved scores; unknown and explicit no-rating observations do not match. */
function v2_country_rating_ids(?array $codes,array &$args):string {
 $regional="SELECT cr.game_id FROM game_market_ratings cr WHERE cr.status='ok' AND cr.rating BETWEEN 1 AND 5 AND cr.checked_at>0";
 if($codes!==null){$regional.=' AND cr.market_code IN ('.implode(',',array_fill(0,count($codes),'?')).')';array_push($args,...$codes);}
 // Match the canonical storefront projection; regional measurements win ties.
 $regional.=" AND NOT EXISTS (SELECT 1 FROM game_metrics cm WHERE cm.game_id=cr.game_id AND cm.rating_source='google_play' AND cm.rating_scope=cr.market_code AND cm.rating_checked_at>cr.checked_at AND (cm.rating BETWEEN 1 AND 5 OR (cm.rating IS NULL AND cm.rating_count=0)))";
 $canonical="SELECT cm.game_id FROM game_metrics cm WHERE cm.rating_source='google_play' AND LENGTH(cm.rating_scope)=2 AND cm.rating BETWEEN 1 AND 5 AND cm.rating_checked_at>0 AND NOT EXISTS (SELECT 1 FROM game_market_ratings cr WHERE cr.game_id=cm.game_id AND cr.market_code=cm.rating_scope AND cr.checked_at>=cm.rating_checked_at AND cr.status IN ('ok','not_rated'))";
 if($codes!==null){$canonical.=' AND cm.rating_scope IN ('.implode(',',array_fill(0,count($codes),'?')).')';array_push($args,...$codes);}
 return 'SELECT country_scores.game_id FROM ('.$regional.' UNION '.$canonical.') country_scores';
}
function v2_country_options():array {
 return v2_query("SELECT m.code,m.name FROM rating_markets m WHERE EXISTS (SELECT 1 FROM game_market_ratings r WHERE r.market_code=m.code AND r.status='ok' AND r.rating BETWEEN 1 AND 5 AND r.checked_at>0) OR (EXISTS (SELECT 1 FROM game_metrics cm WHERE cm.rating_source='google_play' AND cm.rating_scope=m.code AND cm.rating BETWEEN 1 AND 5 AND cm.rating_checked_at>0)) ORDER BY m.name")->fetchAll(PDO::FETCH_ASSOC);
}
function v2_country_filter(mixed $raw):array {
 if(!is_string($raw)||strlen($raw)>750)throw new InvalidArgumentException('Invalid country filter');
 if($raw===''||$raw==='all')return [];
 $values=explode(',',$raw);if(count($values)>250)throw new InvalidArgumentException('Too many countries');
 $allowed=array_column(v2_country_options(),'code');$allowed[]='none';
 foreach($values as $value)if(!in_array($value,$allowed,true))throw new InvalidArgumentException('Unknown rating country');
 $values=array_values(array_unique($values));sort($values,SORT_STRING);return $values;
}
function v2_country_condition(array $values,array &$args):string {
 if(!$values)return '';
 $parts=[];$codes=array_values(array_diff($values,['none']));
 if(in_array('none',$values,true))$parts[]='g.id NOT IN ('.v2_country_rating_ids(null,$args).')';
 if($codes)$parts[]='g.id IN ('.v2_country_rating_ids($codes,$args).')';
 return '('.implode(' OR ',$parts).')';
}
