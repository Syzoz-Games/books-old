<?php
declare(strict_types=1);require_once __DIR__.'/catalog-record-write.php';require_once __DIR__.'/play-observation.php';require_once __DIR__.'/history-write.php';
require_once dirname(__DIR__).'/apkpure-explorer/metadata-sync.php';
require_once __DIR__.'/play-worker-patch.php';
require_once __DIR__.'/market-row-write.php';
require_once __DIR__.'/play-release-policy.php';
require_once __DIR__.'/play-availability.php';
/** Accepts successful Play discovery envelopes or explicit removed observations. */
function v2_apply_play_catalog_batch(array $records,?array $history=null,bool $workerPatch=false):array {
 if(!$records||count($records)>500||array_is_list($records))throw new InvalidArgumentException('Invalid Play catalog batch');
 $prepared=[];
 foreach($records as $package=>$record){if(!github_metadata_package($package)||!is_array($record))throw new InvalidArgumentException('Invalid Play record');
  $countryEvidence=v2_play_country_evidence($package,$record);
  $storefront=$record['storefront']??'US';$installAt=$record['install_checked_at']??($record['play']['checked_at']??null);
  if(($record['availability']??null)==='removed'){$at=$record['checked_at']??null;if(!is_int($at)||$at<1||$at>time()+300)throw new InvalidArgumentException('Invalid removal timestamp');$prepared[$package]=['removed_at'=>$at,'countryEvidence'=>$countryEvidence];continue;}
  $metadata=$record['metadata']??null;$play=$record['play']??null;$commerce=$record['commerce']??[];$categories=$record['categories']??null;
  if(!is_array($metadata)||!is_array($play)||($play['package']??null)!==$package||!is_array($commerce)||!is_array($categories)||!array_is_list($categories)||(!$categories&&!$workerPatch)||count($categories)>40)throw new InvalidArgumentException('Incomplete Play listing');
  if(!$categories&&(!is_string($record['existing_non_game_category']??null)||!preg_match('/^[A-Z][A-Z_]+$/D',$record['existing_non_game_category'])||str_starts_with($record['existing_non_game_category'],'GAME_')))throw new InvalidArgumentException('Missing verified non-game category');
  // Old workers can still submit provider-padded versions; normalize at the host too.
  if($workerPatch&&is_string($metadata['version_name']??null))$metadata['version_name']=trim($metadata['version_name']);
  github_metadata_detail($metadata,$package);
  $contactsDeferred=$workerPatch?v2_prepare_optional_play_contacts($play):0;
  if($workerPatch){if(array_key_exists('description_short',$metadata))throw new InvalidArgumentException('Worker descriptions are excluded');v2_validate_play_worker_patch($play,$package);}
  if(isset($play['release_fallback_ts'])&&(!$workerPatch||!is_string($metadata['update_date']??null)||strtotime($metadata['update_date'])!==$play['release_fallback_ts']))throw new InvalidArgumentException('Fallback must match the verified update date');
  foreach($categories as $cat)if(!is_string($cat)||!preg_match('/^GAME_[A-Z]+(?:_[A-Z]+)*$/D',$cat))throw new InvalidArgumentException('Invalid Play game category');$categories=array_values(array_unique(array_map('strtolower',$categories)));sort($categories,SORT_STRING);
  $fields=['title'=>$metadata['title']??null,'url'=>'https://play.google.com/store/apps/details?id='.$package];if($categories)$fields['category']=$categories[0];
  foreach(['developer'=>'developer','version_name'=>'version','update_date'=>'updated_date'] as $source=>$target)if(array_key_exists($source,$metadata)&&$metadata[$source]!==null)$fields[$target]=$metadata[$source];
  if(isset($metadata['update_date']))$fields['updated_source']='google_play';
  if(array_key_exists('icon_url',$metadata))$fields['icon']=$metadata['icon_url'];elseif(isset($metadata['icon']['thumbnail']['url']))$fields['icon']=$metadata['icon']['thumbnail']['url'];
  if(isset($metadata['asset']['size']))$fields['size']=(string)$metadata['asset']['size'];
  if($workerPatch&&array_key_exists('header_image',$play))$fields['card_image']=$play['header_image'];
  foreach(['is_free','ads_supported','iap'] as $key)if(array_key_exists($key,$commerce)){if($commerce[$key]!==null&&!in_array($commerce[$key],[true,false,0,1],true))throw new InvalidArgumentException('Invalid commerce flag');$fields[$key]=$commerce[$key]===null?null:(bool)$commerce[$key];}
  if(array_key_exists('price',$commerce))$fields['price']=$commerce['price'];
  if(array_key_exists('iap_range',$commerce))$fields['iap_range']=$commerce['iap_range'];
  $core=['provider'=>'google_play','package'=>$package,'checked_at'=>$play['checked_at']??null,'fields'=>$fields];v2_validate_catalog_record($core);$marketRows=$record['market_ratings']??[];if(!is_array($marketRows))throw new InvalidArgumentException('Invalid regional observations');v2_validate_market_rows($marketRows,true);$prepared[$package]=compact('core','play','categories','marketRows','contactsDeferred','countryEvidence','storefront','installAt');
 }
 if($workerPatch&&$history===null){$samples=[];foreach($prepared as $package=>$record){$p=$record['play']??[];if(is_int($p['install_count']??null))$samples[]=['package'=>$package,'revision'=>$record['installAt'],'points'=>[['observed_at'=>$record['installAt'],'total_installs'=>$p['install_count'],'period'=>1]]];}if($samples)$history=['schema'=>1,'mode'=>'merge','games'=>$samples];}
 if($history!==null){$validated=history_validate($history,time());foreach($validated['games'] as $game){$p=$prepared[$game['package']]['play']??null;$point=$game['points'][0]??null;if(!$p||!is_int($p['install_count']??null)||count($game['points'])!==1||$game['revision']!==$prepared[$game['package']]['installAt']||$point['observed_at']!==$prepared[$game['package']]['installAt']||$point['total_installs']!==$p['install_count']||$point['period']!==1)throw new InvalidArgumentException('History must match the Play observation');}}
 ksort($prepared,SORT_STRING);$db=catalog_v2_db();return v2_atomic($db,function()use($db,$prepared,$history,$workerPatch){$out=['created'=>0,'metadata_updated'=>0,'removed_observations'=>0,'metric_fields_updated'=>0,'details_saved'=>0,'regional_ratings_saved'=>0,'regional_ratings_deferred'=>0,'contacts_deferred'=>0];
  // Existing games can initialize their one-to-one child rows as a batch.
  // Lock parents in package order, matching the normal canonical writer.
  $existingChildren=[];$preserveRelease=[];$packages=array_keys($prepared);
  $q=$db->prepare('SELECT id,package,catalog_checked_at FROM games WHERE package IN ('.implode(',',array_fill(0,count($packages),'?')).') ORDER BY package FOR UPDATE');$q->execute($packages);$existingIds=[];foreach($q->fetchAll() as $row){if($workerPatch)$preserveRelease[(int)$row['id']]=true;$record=$prepared[$row['package']];if(!isset($record['removed_at'])&&$record['core']['checked_at']>(int)($row['catalog_checked_at']??0))$existingIds[]=(int)$row['id'];}
  if($existingIds){foreach(['game_details','game_commerce','game_metrics'] as $table)$db->prepare('INSERT INTO '.$table.'(game_id) VALUES '.implode(',',array_fill(0,count($existingIds),'(?)')).' ON DUPLICATE KEY UPDATE game_id=VALUES(game_id)')->execute($existingIds);$existingChildren=array_fill_keys($existingIds,true);}
  foreach($prepared as $package=>$record){if(isset($record['removed_at'])){$q=$db->prepare("SELECT id FROM games WHERE package=? AND platform='mobile'");$q->execute([$package]);$id=$q->fetchColumn();if($id===false)throw new InvalidArgumentException('Unknown removed game');$r=v2_update_play_metrics((int)$id,['checked_at'=>$record['removed_at'],'availability'=>'removed']);$out['removed_observations']+=(int)in_array('availability',$r['applied'],true);if(in_array('availability',$r['applied'],true))$db->prepare('UPDATE games SET country_availability=? WHERE id=?')->execute([json_encode($record['countryEvidence'],JSON_THROW_ON_ERROR),(int)$id]);continue;}
   $out['contacts_deferred']+=$record['contactsDeferred'];
   if(!$record['categories']){$q=$db->prepare("SELECT id FROM games WHERE package=? AND platform='mobile' FOR UPDATE");$q->execute([$package]);if($q->fetchColumn()===false)throw new InvalidArgumentException('Non-game refresh requires an existing mobile game');}
   $r=v2_upsert_catalog_record($record['core'],$existingChildren);$out['created']+=(int)$r['created'];$out['metadata_updated']+=(int)$r['applied'];
   // Enforce new-games-only at the durable boundary, including replayed queues
   // and old worker versions which still send release fields for saved games.
   if($workerPatch&&!$r['created'])foreach(['release_ts','release_date','release_source','release_fallback_ts','appstorespy_check'] as $key)unset($record['play'][$key]);
   if($r['created']&&isset($record['play']['appstorespy_check']))spy_record_check($db,(int)$r['id'],$package,$record['play']['appstorespy_check']);
   if($r['applied']&&$record['categories']){$db->prepare('DELETE FROM game_categories WHERE game_id=?')->execute([$r['id']]);v2_upsert_rows($db,'game_categories',['game_id','category'],array_map(fn($cat)=>[$r['id'],$cat],$record['categories']));}
   if($workerPatch){$patch=array_intersect_key($record['play'],array_flip(['checked_at','install_count','rating','rating_count','release_ts','release_source']));$patch['availability']='live';$patch['rating_scope']=$record['storefront'];$patch['install_checked_at']=$record['installAt'];$metrics=v2_update_play_metrics((int)$r['id'],$patch);$metrics['details_saved']=v2_save_play_worker_patch((int)$r['id'],$record['play'],(bool)$r['applied']);}
   else $metrics=v2_apply_play_observation($package,$record['play']);
   if($workerPatch&&$r['created']){
    $out['metric_fields_updated']+=(int)v2_resolve_play_release($db,(int)$r['id'],$record['play']['release_fallback_ts']??null);
   }
  if($record['storefront']!=='US')$db->prepare('INSERT IGNORE INTO rating_markets(code,name) VALUES(?,?)')->execute([$record['storefront'],$record['storefront']]);
  if(in_array('availability',$metrics['applied'],true))$db->prepare('UPDATE games SET country_availability=? WHERE id=?')->execute([$record['countryEvidence']===null?null:json_encode($record['countryEvidence'],JSON_THROW_ON_ERROR),(int)$r['id']]);
  if($record['marketRows']){$regional=v2_apply_market_rows($db,(int)$r['id'],$record['marketRows'],true);$out['regional_ratings_saved']+=$regional['saved'];$out['regional_ratings_deferred']+=$regional['deferred'];$out['details_saved']+=$regional['saved'];}
  $out['metric_fields_updated']+=count($metrics['applied']);$out['details_saved']+=$metrics['details_saved'];
  }
  if($history!==null)$out['history']=v2_history_receive($history,null,$preserveRelease);return $out;
 });
}
