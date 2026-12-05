<?php
declare(strict_types=1);
function pipeline_valid_steam_alias(mixed $appid,mixed $canonical,mixed $path):bool {
 return is_int($appid)&&$appid>=1&&$appid<=4294967295&&is_int($canonical)&&$canonical>=1&&$canonical<=4294967295&&$canonical!==$appid&&is_string($path)&&strlen($path)<=512&&preg_match('/^app\/'.$canonical.'(?:\/[^?#]*)?$/D',$path)===1;
}
/** A failed reading is retained as an operational issue, never as zero or a deletion. */
function pipeline_validate_outcomes(string $provider,array $packages,array $success,array $deferred):void {
 if($deferred&&array_is_list($deferred))throw new InvalidArgumentException('Deferred outcomes must be keyed by package');
 $all=array_merge($success,array_keys($deferred));sort($all,SORT_STRING);$expected=$packages;sort($expected,SORT_STRING);if($all!==$expected)throw new InvalidArgumentException('Observation coverage must match the exact claim');
 foreach($deferred as $p=>$r){
  if(!is_array($r)||array_diff(array_keys($r),['code','checked_at','category','source_result','type','windows','title','canonical_appid','store_url_path'])||!is_int($r['checked_at']??null)||$r['checked_at']<1||$r['checked_at']>time()+300)throw new InvalidArgumentException('Invalid deferred observation');
  $code=$r['code']??null;
  if($code==='invalid_saved_identity'){
   $valid=is_string($p)&&strlen($p)<=250&&preg_match($provider==='google_play'?'/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/D':'/^steam:[1-9][0-9]{0,9}$/D',$p)&&($provider==='google_play'||(int)substr($p,6)<=4294967295);
   if($valid)throw new InvalidArgumentException('Valid saved identity cannot be deferred as invalid');
  }
  elseif($code==='provider_read_failed'){if(count($success)===0)throw new InvalidArgumentException('A wholly failed provider batch must retry');}
  elseif($code==='play_country_unconfirmed'){if($provider!=='google_play')throw new InvalidArgumentException('Invalid country provider');}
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
 $ids=array_column($games,'id','package');$rows=[];
 // Validate every evidence payload before any mutation. One multi-row insert
 // preserves per-game issue history without 50 prepare/execute round trips.
 foreach($deferred as $p=>$r){$wire=json_encode($r,JSON_THROW_ON_ERROR);if(strlen($wire)>1024)throw new InvalidArgumentException('Observation evidence too large');$rows[]=[$provider,$ids[$p],$cycle,$r['code'],$r['checked_at'],$r['checked_at'],$wire];}
 foreach(array_chunk($success,500) as $chunk){$d->prepare('DELETE FROM pipeline_observation_issues WHERE provider=? AND game_id IN ('.implode(',',array_fill(0,count($chunk),'?')).')')->execute([$provider,...array_map(fn($p)=>$ids[$p],$chunk)]);}
 foreach(array_chunk($rows,500) as $chunk){$values=[];foreach($chunk as $row)array_push($values,...$row);$d->prepare('INSERT INTO pipeline_observation_issues(provider,game_id,cycle_id,code,first_seen,last_seen,evidence) VALUES '.implode(',',array_fill(0,count($chunk),'(?,?,?,?,?,?,?)')).' ON DUPLICATE KEY UPDATE cycle_id=VALUES(cycle_id),code=VALUES(code),last_seen=VALUES(last_seen),attempts=attempts+1,evidence=VALUES(evidence)')->execute($values);}
 return ['updated_observations'=>count($success),'deferred_observations'=>count($deferred)];
}
