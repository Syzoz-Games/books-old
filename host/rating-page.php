<?php
declare(strict_types=1);
/** Locate rating bands with the existing index; preserve installs/package tie ordering. */
function v2_rating_page(string $base,array $args,bool $descending,int $offset,int $limit=100):array {
 if($offset<0||$limit<1||$limit>100)throw new InvalidArgumentException('Invalid rating page');
 $and=str_contains($base,' WHERE ')?' AND ':' WHERE ';$direction=$descending?'DESC':'ASC';
 $knownBase=$base.$and.'m.rating IS NOT NULL';
 $values=v2_query('SELECT m.rating'.$knownBase.' ORDER BY m.rating '.$direction.',m.game_id '.$direction.' LIMIT '.$limit.' OFFSET '.$offset,$args)->fetchAll(PDO::FETCH_COLUMN);
 $rows=[];$count=count($values);
 if($count){
  // PDO execute stringifies floats at PHP's default precision; retain the exact DOUBLE boundary.
  $first=sprintf('%.17g',(float)$values[0]);$last=sprintf('%.17g',(float)$values[$count-1]);$before=0;
  if($offset)$before=(int)v2_query('SELECT COUNT(*)'.$knownBase.' AND m.rating'.($descending?'>':'<').'?',[...$args,$first])->fetchColumn();
  $low=$descending?$last:$first;$high=$descending?$first:$last;
  $rows=v2_query('SELECT g.id'.$knownBase.' AND m.rating BETWEEN ? AND ? ORDER BY m.rating '.$direction.',m.installs DESC,g.package LIMIT '.$count.' OFFSET '.max(0,$offset-$before),[...$args,$low,$high])->fetchAll();
 }
 if($count<$limit){
  $knownCount=$count?$offset+$count:(int)v2_query('SELECT COUNT(*)'.$knownBase,$args)->fetchColumn();
  $nullBase=str_replace('FORCE INDEX(highest_rating)','FORCE INDEX(most_installed)',$base).$and.'m.rating IS NULL';
  $rows=array_merge($rows,v2_metric_page($nullBase,$args,'installs',max(0,$offset-$knownCount),$limit-$count));
 }
 return $rows;
}
