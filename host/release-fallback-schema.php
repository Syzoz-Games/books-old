<?php
declare(strict_types=1);if(PHP_SAPI!=='cli')exit(1);require __DIR__.'/bootstrap.php';$d=catalog_v2_db();
$column=$d->query("SHOW COLUMNS FROM games LIKE 'release_basis'")->fetch();
if(!str_contains($column['Type'],"'update'"))$d->exec("ALTER TABLE games MODIFY release_basis ENUM('store','first_build','catalog','unknown','update') NOT NULL DEFAULT 'unknown', ALGORITHM=INPLACE, LOCK=NONE");
foreach(['catalog_cards','catalog_games'] as $view){
 $columns=$d->query('SHOW COLUMNS FROM '.$view)->fetchAll(PDO::FETCH_COLUMN);if(in_array('release_basis',$columns,true))continue;
 $definition=$d->query('SHOW CREATE VIEW '.$view)->fetch()['Create View'];
 $definition=preg_replace('/^CREATE /','CREATE OR REPLACE ',$definition,1);
 $definition=preg_replace('/ AS select /',' AS select `g`.`release_basis` AS `release_basis`,',$definition,1,$count);if($count!==1)throw new RuntimeException('Unexpected catalog view');$d->exec($definition);
}
echo json_encode(['ok'=>true,'basis'=>'update']),PHP_EOL;
