<?php
declare(strict_types=1);require_once __DIR__.'/bootstrap.php';
function v2_catalog_generation():string {
 $q=catalog_v2_db()->query("SELECT source_generation FROM catalog_index_state WHERE name='catalog_generation'");$v=$q->fetchColumn();if($v===false)$v='0';if(!preg_match('/^[0-9]+$/D',$v))throw new RuntimeException('Invalid catalog generation');return 'v2:'.$v;
}
function v2_advance_catalog_generation(bool $nicheInputsChanged=false,bool $trendsInputsChanged=true):string {
 $db=catalog_v2_db();if(!$db->inTransaction())throw new LogicException('Generation advance requires the data transaction');
 if($nicheInputsChanged)$db->exec("INSERT INTO catalog_index_state(name,source_generation,ready) VALUES('niche_inputs','1',1) ON DUPLICATE KEY UPDATE source_generation=CAST(source_generation AS UNSIGNED)+1,ready=1");
 if($trendsInputsChanged)$db->exec("INSERT INTO catalog_index_state(name,source_generation,ready) VALUES('trends_inputs','1',1) ON DUPLICATE KEY UPDATE source_generation=CAST(source_generation AS UNSIGNED)+1,ready=1");
 $db->exec("INSERT INTO catalog_index_state(name,source_generation,ready) VALUES('catalog_generation','1',1) ON DUPLICATE KEY UPDATE source_generation=CAST(source_generation AS UNSIGNED)+1,ready=1");return v2_catalog_generation();
}
function v2_update_result_changed(array $result):bool {
 $counters=['created','metadata_updated','metric_fields_updated','removed_observations','metrics_applied','details_saved','release_updated','saved_games'];
 foreach($result as $key=>$value){if(in_array($key,$counters,true)&&is_int($value)&&$value>0)return true;if($key==='applied'&&$value===true)return true;if($value==='published')return true;if(is_array($value)&&v2_update_result_changed($value))return true;}return false;
}

/** Only provider/catalog changes dirty grouping; cache refresh and growth expiry do not. */
function v2_niche_generation(bool $lock=false):string {
 $q=catalog_v2_db()->query("SELECT source_generation FROM catalog_index_state WHERE name='niche_inputs'".($lock?' FOR UPDATE':''));$value=$q->fetchColumn();if($value===false)$value='0';if(!preg_match('/^[0-9]+$/D',$value))throw new RuntimeException('Invalid niche input generation');return 'niche:'.$value;
}

/** Cache scopes include growth only when an active graph node consumes it. */
function v2_trends_generation(array $compiled):string {
 $d=catalog_v2_db();$read=function(string $name)use($d):string{$q=$d->prepare('SELECT source_generation FROM catalog_index_state WHERE name=?');$q->execute([$name]);$value=$q->fetchColumn();if($value===false)$value='0';if(!preg_match('/^[0-9]+$/D',$value))throw new RuntimeException('Invalid Trends generation');return (string)$value;};
 $value='trends:'.$read('trends_inputs');foreach($compiled['catalogs']??[] as $request)if(in_array($request['order']??'', ['growth','new_growth'],true))return $value.':growth:'.$read('trends_growth');foreach($compiled['trace'] as $step)if($step['type']==='growth')return $value.':growth:'.$read('trends_growth');return $value;
}
function v2_advance_trends_growth():void {
 $d=catalog_v2_db();if(!$d->inTransaction())throw new LogicException('Growth generation requires transaction');
 $d->exec("INSERT INTO catalog_index_state(name,source_generation,ready) VALUES('trends_growth','1',1) ON DUPLICATE KEY UPDATE source_generation=CAST(source_generation AS UNSIGNED)+1,ready=1");
}
/** In-memory comparison of the only growth values used by Trends. */
function v2_trends_growth_fingerprint(array $ids):string {
 sort($ids,SORT_NUMERIC);$hash=hash_init('sha256');foreach(array_chunk($ids,500) as $batch){$q=catalog_v2_db()->prepare('SELECT game_id,window_days,daily_rate FROM growth_rates WHERE window_days IN (7,30) AND game_id IN ('.implode(',',array_fill(0,count($batch),'?')).') ORDER BY game_id,window_days');$q->execute($batch);foreach($q->fetchAll(PDO::FETCH_NUM) as $row)hash_update($hash,json_encode($row,JSON_THROW_ON_ERROR));}return hash_final($hash);
}
