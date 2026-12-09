<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';require __DIR__.'/pipeline-issues.php';
$d=catalog_v2_db();if($d->query('SELECT DATABASE()')->fetchColumn()!=='syzondmr_capacity_test')throw new LogicException('Isolated database required');
$d->exec("CREATE TEMPORARY TABLE games(id BIGINT PRIMARY KEY,package VARCHAR(250),country_availability TEXT NULL,availability_checked_at BIGINT,availability VARCHAR(20),installs BIGINT) ENGINE=InnoDB");
$ddl=$d->query('SHOW CREATE TABLE pipeline_observation_issues')->fetch(PDO::FETCH_NUM)[1];$d->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl,1));
function persistence_check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$c=json_decode(file_get_contents(__DIR__.'/play-release-regions.json'),true);$p='com.example.partial';$at=time()-20;$games=[['id'=>1,'package'=>$p]];
$e=['schema'=>1,'package'=>$p,'version'=>$c['source_version'],'markets'=>['US'=>['state'=>'not_found','checked_at'=>$at]]];
$d->beginTransaction();try{
 $d->prepare("INSERT INTO games VALUES(1,?,NULL,?,'live',12345)")->execute([$p,$at-10]);
 $save=function(array $e,int $clock)use($d,$p,$games){return pipeline_save_outcomes($d,99,'google_play',$games,[],[$p=>['code'=>'play_country_unconfirmed','checked_at'=>$clock,'country_availability'=>$e]]);};
 $read=fn()=>$d->query('SELECT * FROM games WHERE id=1')->fetch(PDO::FETCH_ASSOC);
 $save($e,$at);$row=$read();persistence_check(json_decode($row['country_availability'],true)===$e,'Evidence missing');persistence_check($row['availability']==='live'&&(int)$row['installs']===12345&&(int)$row['availability_checked_at']===$at-10,'Partial changed canonical data');
 $save($e,$at);persistence_check($read()===$row,'Replay changed game');
 $old=$e;$old['markets']['US']['checked_at']=$at-1;$save($old,$at);persistence_check($read()===$row,'Stale evidence overwrote');
 $new=$e;$new['markets']['GB']=['state'=>'not_found','checked_at'=>$at+1];$save($new,$at+1);persistence_check(json_decode($read()['country_availability'],true)===$new,'New progress not saved');
 $d->prepare('UPDATE games SET country_availability=NULL,availability_checked_at=? WHERE id=1')->execute([$at+10]);$save($new,$at+1);persistence_check($read()['country_availability']===null,'Old evidence resurrected after successful listing');
 echo "Partial country persistence tests passed; canonical fields unchanged; rolled back\n";
}finally{$d->rollBack();}
