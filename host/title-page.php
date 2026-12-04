<?php
declare(strict_types=1);
/** Locate the boundary prefix buckets through an index, then sort only those buckets by full title. */
function v2_title_page(string $platform,int $offset,bool $descending=false,string $availability='all',array $countries=[]):array {
 if(!in_array($platform,['all','mobile','windows'],true)||$offset<0||!in_array($availability,['all','live','removed'],true))throw new InvalidArgumentException('Invalid title page');
 $d=catalog_v2_db();$index=$platform==='all'?'title_page':'platform_title_page';$base=" FROM games g FORCE INDEX($index)";$scope=$platform==='all'?[]:['platform=?'];$args=$platform==='all'?[]:[$platform];if($availability!=='all')$scope[]=$availability==='removed'?"availability='removed'":"availability<>'removed'";if($countries)$scope[]=v2_country_condition($countries,$args);$where=$scope?' WHERE '.implode(' AND ',$scope):'';$direction=$descending?'DESC':'ASC';
 $probe=function(int $position)use($d,$base,$where,$args,$direction){$q=$d->prepare('SELECT title_sort'.$base.$where.' ORDER BY title_sort '.$direction.' LIMIT 1 OFFSET '.$position);$q->execute($args);return $q->fetch();};
 $first=$probe($offset);if($first===false)return [];$last=$probe($offset+99);$low=$first['title_sort'];$high=$last===false?false:$last['title_sort'];
 $before=$scope;$beforeArgs=$args;
 if($low===null){$before[]=$descending?'title_sort IS NOT NULL':'0=1';}
 else{$before[]=$descending?'title_sort>?':'(title_sort IS NULL OR title_sort<?)';$beforeArgs[]=$low;}
 $q=$d->prepare('SELECT COUNT(*)'.$base.' WHERE '.implode(' AND ',$before));$q->execute($beforeArgs);$within=$offset-(int)$q->fetchColumn();
 $bounds=$scope;$values=$args;
 if($low===null){if($descending)$bounds[]='title_sort IS NULL';}
 else{$bounds[]=$descending?'(title_sort<=? OR title_sort IS NULL)':'title_sort>=?';$values[]=$low;}
 if($high!==false){if($high===null){if(!$descending)$bounds[]='title_sort IS NULL';}else{$bounds[]=$descending?'title_sort>=?':'(title_sort<=? OR title_sort IS NULL)';$values[]=$high;}}
 $q=$d->prepare('SELECT id'.$base.($bounds?' WHERE '.implode(' AND ',$bounds):'').' ORDER BY title '.$direction.',package LIMIT 100 OFFSET '.max(0,$within));$q->execute($values);return $q->fetchAll();
}
