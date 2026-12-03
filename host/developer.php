<?php
declare(strict_types=1);require_once __DIR__.'/browse.php';
require_once __DIR__.'/transactions.php';
function v2_developer_games(array $r):array{
 return v2_atomic(catalog_v2_db(),fn()=>v2_developer_games_snapshot($r));
}
function v2_developer_games_snapshot(array $r):array{
 $package=$r['package']??null;$search=$r['q']??'';$order=$r['order']??'newest';$page=$r['page']??1;
 if(!is_string($package)||!preg_match('/^(?:steam:[1-9][0-9]{0,9}|[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+)$/D',$package)||strlen($package)>250)throw new InvalidArgumentException('Invalid game identity');
 if(!is_string($search)||strlen($search)>200||!preg_match('//u',$search)||!is_string($order)||!in_array($order,['newest','title','installs'],true)||!is_scalar($page)||!preg_match('/^[0-9]{1,9}$/D',(string)$page))throw new InvalidArgumentException('Invalid developer filter');
 $game=v2_query('SELECT developer,platform FROM games WHERE package=?',[$package])->fetch();if(!$game||trim($game['developer']??'')==='')throw new InvalidArgumentException('No saved developer');
 $where='g.developer=? COLLATE utf8mb4_bin AND g.platform=?';$args=[$game['developer'],$game['platform']];
 $availability=null;if($game['platform']==='mobile'){$availability=['live'=>0,'removed'=>0,'unknown'=>0,'total'=>0];foreach(v2_query('SELECT availability,COUNT(*) n FROM games g WHERE '.$where.' GROUP BY availability',$args) as $row){$availability[$row['availability']]=(int)$row['n'];$availability['total']+=(int)$row['n'];}}
 if(trim($search)!==''){$where.=' AND (g.title REGEXP BINARY ? OR g.package REGEXP BINARY ?)';$pattern=v2_literal_search(trim($search));array_push($args,$pattern,$pattern);// Exact developer/platform scope is already indexed; global FTS would scan unrelated games.
 }
 $total=(int)v2_query('SELECT COUNT(*) FROM games g WHERE '.$where,$args)->fetchColumn();$pages=max(1,(int)ceil($total/100));$page=min($pages,max(1,(int)$page));
 $release='g.release_ts'; // Canonical date includes explicitly labelled update-date fallbacks.
 $sort=['newest'=>$release.' IS NULL,'.$release.' DESC,g.package','title'=>'g.title,g.package','installs'=>'m.installs DESC,g.package'][$order];$join=$order==='installs'?' LEFT JOIN game_metrics m ON m.game_id=g.id':'';
 $ids=v2_query('SELECT g.id FROM games g'.$join.' WHERE '.$where.' ORDER BY '.$sort.' LIMIT 100 OFFSET '.(($page-1)*100),$args)->fetchAll(PDO::FETCH_COLUMN);$rows=[];if($ids){$by=array_column(v2_query('SELECT * FROM catalog_cards WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids)->fetchAll(),null,'id');foreach($ids as $id)$rows[]=$by[$id];}
 return ['developer'=>['name'=>$game['developer'],'platform'=>$game['platform'],'identity'=>'saved_name'],'availability'=>$availability,'games'=>$rows,'total'=>$total,'page'=>$page,'pages'=>$pages,'page_size'=>100];
}
