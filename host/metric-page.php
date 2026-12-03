<?php
declare(strict_types=1);
/** Resolve indexed metric boundaries, then order only the relevant value bands by package. */
function v2_metric_page(string $base,array $args,string $column,int $offset,int $limit=100,string $tieOrder='g.package'):array {
 if(!in_array($tieOrder,['g.package','g.release_ts IS NULL,g.release_ts DESC,g.package'],true))throw new InvalidArgumentException('Invalid metric tie order');
 if(!in_array($column,['installs','rating_count'],true))throw new InvalidArgumentException('Invalid metric');
 $field='m.'.$column;
 // With no filters, the foreign key guarantees every metric has a game; avoid a million redundant lookups on deep pages.
 $metricBase=preg_match('/^ FROM game_metrics m FORCE INDEX\([a-z_]+\) STRAIGHT_JOIN games g ON g.id=m.game_id$/D',$base)?str_replace(' STRAIGHT_JOIN games g ON g.id=m.game_id','',$base):$base;
 $values=v2_query('SELECT '.$field.$metricBase.' ORDER BY '.$field.' DESC,m.game_id DESC LIMIT '.$limit.' OFFSET '.$offset,$args)->fetchAll(PDO::FETCH_COLUMN);if(!$values)return [];
 $first=$values[0];$last=$values[array_key_last($values)];$and=str_contains($base,' WHERE ')?' AND ':' WHERE ';
 $before=0;if($offset){$higher=$first===null?$field.' IS NOT NULL':$field.'>?';$before=(int)v2_query('SELECT COUNT(*)'.$metricBase.$and.$higher,$first===null?$args:[...$args,$first])->fetchColumn();}
 if($first===$last){$predicate=$first===null?$field.' IS NULL':$field.'=?';$rangeArgs=$first===null?$args:[...$args,$first];$sort=$tieOrder;
  // Large equal-value groups (especially unknown/zero counts) can stream in package order.
  if($tieOrder==='g.package')$base=preg_replace('/ FROM game_metrics m FORCE INDEX\([a-z_]+\) STRAIGHT_JOIN games g ON g.id=m.game_id/',' FROM games g FORCE INDEX(package) STRAIGHT_JOIN game_metrics m ON m.game_id=g.id',$base);
 }elseif($last===null){$predicate='('.$field.'<=? OR '.$field.' IS NULL)';$rangeArgs=[...$args,$first];$sort=$field.' DESC,'.$tieOrder;}
 else{$predicate=$field.' BETWEEN ? AND ?';$rangeArgs=[...$args,$last,$first];$sort=$field.' DESC,'.$tieOrder;}
 return v2_query('SELECT g.id'.$base.$and.$predicate.' ORDER BY '.$sort.' LIMIT '.$limit.' OFFSET '.max(0,$offset-$before),$rangeArgs)->fetchAll();
}
