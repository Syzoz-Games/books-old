<?php
declare(strict_types=1);
function pipeline_valid_steam_alias(mixed $appid,mixed $canonical,mixed $path):bool {
 return is_int($appid)&&$appid>=1&&$appid<=4294967295&&is_int($canonical)&&$canonical>=1&&$canonical<=4294967295&&$canonical!==$appid&&is_string($path)&&strlen($path)<=512&&preg_match('/^app\/'.$canonical.'(?:\/[^?#]*)?$/D',$path)===1;
}
/** Country checks are runner evidence, not a request to mutate listing status. */
function v2_play_partial_country_evidence(string $package,mixed $e,int $at):array {
 static $config=null;$config??=json_decode(file_get_contents(__DIR__.'/play-release-regions.json'),true,512,JSON_THROW_ON_ERROR);
 $regions=array_values(array_unique(array_merge(['US','GB','IN','BR','DE','JP','KR','ID','CA','AU'],$config['regions'])));
 if($at<1||$at>time()+300||!is_array($e)||array_diff(array_keys($e),['schema','package','version','markets'])||($e['schema']??null)!==1||($e['package']??null)!==$package||($e['version']??null)!==$config['source_version']||!is_array($e['markets']??null)||!$e['markets']||array_is_list($e['markets'])||strlen(json_encode($e,JSON_THROW_ON_ERROR))>32768)throw new InvalidArgumentException('Invalid partial country evidence');
 foreach($e['markets'] as $code=>$r)if(!in_array($code,$regions,true)||!is_array($r)||array_diff(array_keys($r),['state','checked_at'])||!in_array($r['state']??null,['live','not_found'],true)||!is_int($r['checked_at']??null)||$r['checked_at']<max(1,$at-86400)||$r['checked_at']>$at)throw new InvalidArgumentException('Invalid partial country observation');
 return $e;
}
function pipeline_country_evidence_newer(?string $saved,array $incoming):bool {
 $latest=max(array_column($incoming['markets'],'checked_at'));
 $previous=$saved===null?null:json_decode($saved,true);
 $old=0;foreach(($previous['markets']??[]) as $r)if(is_array($r)&&is_int($r['checked_at']??null))$old=max($old,$r['checked_at']);
 return $latest>$old;
}
/** A failed reading is retained as an operational issue, never as zero or a deletion. */
function pipeline_validate_outcomes(string $provider,array $packages,array $success,array $deferred):void {
 if($deferred&&array_is_list($deferred))throw new InvalidArgumentException('Deferred outcomes must be keyed by package');
 $all=array_merge($success,array_keys($deferred));sort($all,SORT_STRING);$expected=$packages;sort($expected,SORT_STRING);if($all!==$expected)throw new InvalidArgumentException('Observation coverage must match the exact claim');
 foreach($deferred as $p=>$r){
  if(!is_array($r)||array_diff(array_keys($r),['code','checked_at','category','source_result','type','windows','title','canonical_appid','store_url_path','country_availability'])||!is_int($r['checked_at']??null)||$r['checked_at']<1||$r['checked_at']>time()+300)throw new InvalidArgumentException('Invalid deferred observation');
  $code=$r['code']??null;
  if(array_key_exists('country_availability',$r)&&($provider!=='google_play'||$code!=='play_country_unconfirmed'))throw new InvalidArgumentException('Country evidence requires Play unconfirmed outcome');
  if($code==='invalid_saved_identity'){
   $valid=is_string($p)&&strlen($p)<=250&&preg_match($provider==='google_play'?'/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/D':'/^steam:[1-9][0-9]{0,9}$/D',$p)&&($provider==='google_play'||(int)substr($p,6)<=4294967295);
   if($valid)throw new InvalidArgumentException('Valid saved identity cannot be deferred as invalid');
  }
  elseif($code==='provider_read_failed'){if(count($success)===0)throw new InvalidArgumentException('A wholly failed provider batch must retry');}
  elseif($code==='play_country_unconfirmed'){if($provider!=='google_play')throw new InvalidArgumentException('Invalid country provider');if(array_key_exists('country_availability',$r))v2_play_partial_country_evidence($p,$r['country_availability'],$r['checked_at']);}
  elseif($code==='play_category_unavailable'){if($provider!=='google_play')throw new InvalidArgumentException('Invalid category provider');}
  elseif($code==='play_non_game_category'){if($provider!=='google_play'||!is_string($r['category']??null)||!preg_match('/^[A-Z][A-Z_]{1,79}$/D',$r['category'])||str_starts_with($r['category'],'GAME_'))throw new InvalidArgumentException('Invalid non-game evidence');}
  elseif($code==='steam_listing_unavailable'){if($provider!=='steam'||!is_int($r['source_result']??null)||$r['source_result']<0||$r['source_result']===1||$r['source_result']>10000)throw new InvalidArgumentException('Invalid unavailable evidence');}
  elseif($code==='steam_title_unavailable'){if($provider!=='steam'||($r['source_result']??null)!==1||($r['title']??null)!=='')throw new InvalidArgumentException('Invalid missing title evidence');}
  elseif($code==='steam_platform_unavailable'){if($provider!=='steam'||($r['source_result']??null)!==1||!array_key_exists('windows',$r)||$r['windows']!==null)throw new InvalidArgumentException('Invalid missing platform evidence');}
  elseif($code==='steam_identity_alias'){if($provider!=='steam'||($r['source_result']??null)!==1||!pipeline_valid_steam_alias((int)substr($p,6),$r['canonical_appid']??null,$r['store_url_path']??null))throw new InvalidArgumentException('Invalid Steam alias evidence');}
  elseif($code==='steam_ineligible_listing'){if($provider!=='steam'||($r['source_result']??null)!==1||!((is_int($r['type']??null)&&$r['type']!==0)||($r['windows']??null)===false))throw new InvalidArgumentException('Invalid eligibility evidence');}
  else throw new InvalidArgumentException('Unknown deferred outcome');
 }
}
function pipeline_save_outcomes(PDO $d,int $cycle,string $provider,array $games,array $success,array $deferred):array {
 $ids=array_column($games,'id','package');$rows=[];$countries=[];
 // Validate every evidence payload before any mutation. One multi-row insert
 // preserves per-game issue history without 50 prepare/execute round trips.
 foreach($deferred as $p=>$r){$wire=json_encode($r,JSON_THROW_ON_ERROR);if(strlen($wire)>(isset($r['country_availability'])?32768:1024))throw new InvalidArgumentException('Observation evidence too large');if(array_key_exists('country_availability',$r)){if($provider!=='google_play'||($r['code']??null)!=='play_country_unconfirmed')throw new InvalidArgumentException('Invalid country evidence outcome');$countries[$ids[$p]]=v2_play_partial_country_evidence($p,$r['country_availability'],$r['checked_at']);}$rows[]=[$provider,$ids[$p],$cycle,$r['code'],$r['checked_at'],$r['checked_at'],$wire];}
 if($countries){if(!$d->inTransaction())throw new LogicException('Country evidence requires atomic outcome transaction');ksort($countries,SORT_NUMERIC);$read=$d->prepare('SELECT country_availability,availability_checked_at FROM games WHERE id=? FOR UPDATE');$write=$d->prepare('UPDATE games SET country_availability=? WHERE id=?');foreach($countries as $id=>$e){$read->execute([$id]);$saved=$read->fetch(PDO::FETCH_ASSOC);if($saved===false)throw new InvalidArgumentException('Unknown country evidence game');if(max(array_column($e['markets'],'checked_at'))>(int)($saved['availability_checked_at']??0)&&pipeline_country_evidence_newer($saved['country_availability'],$e))$write->execute([json_encode($e,JSON_THROW_ON_ERROR),$id]);}}
 foreach(array_chunk($success,500) as $chunk){$d->prepare('DELETE FROM pipeline_observation_issues WHERE provider=? AND game_id IN ('.implode(',',array_fill(0,count($chunk),'?')).')')->execute([$provider,...array_map(fn($p)=>$ids[$p],$chunk)]);}
 foreach(array_chunk($rows,500) as $chunk){$values=[];foreach($chunk as $row)array_push($values,...$row);$d->prepare('INSERT INTO pipeline_observation_issues(provider,game_id,cycle_id,code,first_seen,last_seen,evidence) VALUES '.implode(',',array_fill(0,count($chunk),'(?,?,?,?,?,?,?)')).' ON DUPLICATE KEY UPDATE cycle_id=VALUES(cycle_id),code=VALUES(code),last_seen=VALUES(last_seen),attempts=attempts+1,evidence=VALUES(evidence)')->execute($values);}
 return ['updated_observations'=>count($success),'deferred_observations'=>count($deferred)];
}
