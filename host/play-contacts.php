<?php
declare(strict_types=1);

/** Only displayed, listing-scoped contact values. Names and publisher links have existing owners. */
function v2_play_contact_fields():array {return ['website','support_email','developer_email','phone','address'];}
function v2_validate_play_contacts(array $contacts):array {
 $keys=array_keys($contacts);sort($keys,SORT_STRING);$expected=v2_play_contact_fields();sort($expected,SORT_STRING);
 if($keys!==$expected)throw new InvalidArgumentException('Incomplete Play contacts');$out=[];
 foreach(v2_play_contact_fields() as $key){$value=$contacts[$key];if($value===null){$out[$key]=null;continue;}
  $limit=$key==='website'?8192:(str_ends_with($key,'email')?320:2000);
  if(!is_string($value)||!preg_match('//u',$value)||strlen($value)>$limit)throw new InvalidArgumentException('Invalid contact text');$value=trim($value);
  if($value===''){$out[$key]=null;continue;}
  if($key==='website'){
   $url=parse_url($value);if($url===false||!in_array(strtolower($url['scheme']??''),['http','https'],true)||empty($url['host'])||isset($url['user'])||isset($url['pass'])||!filter_var($value,FILTER_VALIDATE_URL))throw new InvalidArgumentException('Invalid contact website');
  }elseif(str_ends_with($key,'email')&&!filter_var($value,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Invalid contact email');
  $out[$key]=$value;
 }
 return $out;
}
/** Missing whole projection preserves data; a recognized empty structure clears old fields. */
function v2_play_contacts_from_field(mixed $value):?array {
 if($value===null)return null;if(!is_array($value)||!array_is_list($value))throw new InvalidArgumentException('Invalid contact structure');
 $slot=static function(array $path)use($value):mixed{$current=$value;foreach($path as $index){if($current===null)return null;if(!is_array($current)||!array_is_list($current))throw new InvalidArgumentException('Invalid contact structure');$current=$current[$index]??null;}return $current;};
 return v2_validate_play_contacts(['website'=>$slot([0,5,2]),'support_email'=>$slot([1,0]),'developer_email'=>$slot([4,1,0]),'phone'=>$slot([4,3]),'address'=>$slot([4,2,0])]);
}
/** Independent contact clock; caller owns the surrounding canonical transaction. */
function v2_save_play_contacts(PDO $db,int $gameId,array $contacts,int $checkedAt):bool {
 $contacts=v2_validate_play_contacts($contacts);if($gameId<1||$checkedAt<1||$checkedAt>time()+300)throw new InvalidArgumentException('Invalid contact observation');
 if(!$db->inTransaction())throw new LogicException('Contact write requires a transaction');
 $query=$db->prepare('SELECT platform FROM games WHERE id=? FOR UPDATE');$query->execute([$gameId]);if($query->fetchColumn()!=='mobile')throw new InvalidArgumentException('Unknown mobile game');
 $db->prepare('INSERT IGNORE INTO play_details(game_id,listing_only) VALUES(?,1)')->execute([$gameId]);
 $query=$db->prepare('SELECT contacts_checked_at FROM play_details WHERE game_id=? FOR UPDATE');$query->execute([$gameId]);$old=$query->fetchColumn();if($old!==false&&$old!==null&&(int)$old>=$checkedAt)return false;
 $set=implode(',',array_map(static fn($field)=>'`'.$field.'`=?',v2_play_contact_fields()));
 $query=$db->prepare('UPDATE play_details SET '.$set.',contacts_checked_at=? WHERE game_id=?');$query->execute([...array_values($contacts),$checkedAt,$gameId]);return true;
}
/** Batch equivalent of contact writes; clocks remain independent of catalog freshness. */
function v2_save_play_contacts_batch(PDO $db,array $items):int {
 if(!$db->inTransaction())throw new LogicException('Contact write requires a transaction');
 if(!$items)return 0;if(count($items)>500)throw new InvalidArgumentException('Contact batch too large');
 $rows=[];foreach($items as $item){$id=$item['id'];$at=$item['checked_at'];
  if(!is_int($id)||$id<1||isset($rows[$id])||!is_int($at)||$at<1||$at>time()+300)throw new InvalidArgumentException('Invalid contact observation');
  $rows[$id]=['contacts'=>v2_validate_play_contacts($item['contacts']),'at'=>$at];
 }
 ksort($rows,SORT_NUMERIC);$ids=array_keys($rows);$marks=implode(',',array_fill(0,count($ids),'?'));
 $q=$db->prepare("SELECT id,platform FROM games WHERE id IN ($marks) ORDER BY id FOR UPDATE");$q->execute($ids);$parents=$q->fetchAll(PDO::FETCH_KEY_PAIR);
 if(count($parents)!==count($ids)||array_diff($parents,['mobile']))throw new InvalidArgumentException('Unknown mobile game');
 $db->prepare('INSERT IGNORE INTO play_details(game_id,listing_only) VALUES '.implode(',',array_fill(0,count($ids),'(?,1)')))->execute($ids);
 $q=$db->prepare("SELECT game_id,contacts_checked_at FROM play_details WHERE game_id IN ($marks) ORDER BY game_id FOR UPDATE");$q->execute($ids);$clocks=$q->fetchAll(PDO::FETCH_KEY_PAIR);
 $values=[];$count=0;foreach($rows as $id=>$row){if($clocks[$id]!==null&&(int)$clocks[$id]>=$row['at'])continue;array_push($values,$id,...array_values($row['contacts']));$values[]=$row['at'];$count++;}
 if($count){$cols=['game_id',...v2_play_contact_fields(),'contacts_checked_at'];$updates=implode(',',array_map(static fn($c)=>"`$c`=VALUES(`$c`)",array_slice($cols,1)));
  $db->prepare('INSERT INTO play_details (`'.implode('`,`',$cols).'`) VALUES '.implode(',',array_fill(0,$count,'('.implode(',',array_fill(0,count($cols),'?')).')')).' ON DUPLICATE KEY UPDATE '.$updates)->execute($values);
 }
 return $count;
}

/** Existing developer API shape, deriving identity from the canonical game rather than copying it. */
function v2_read_play_contacts(PDO $db,string $package):?array {
 $query=$db->prepare("SELECT g.developer,p.publisher_url,p.website,p.support_email,p.developer_email,p.phone,p.address,p.contacts_checked_at FROM games g JOIN play_details p ON p.game_id=g.id WHERE g.package=? AND g.platform='mobile'");$query->execute([$package]);$row=$query->fetch(PDO::FETCH_ASSOC);if(!$row||$row['contacts_checked_at']===null)return null;
 return ['status'=>'ok','account_type'=>$row['phone']!==null&&$row['phone']!==''?'Organization':'Individual','account_type_inferred'=>true,'name'=>$row['developer'],'website'=>$row['website'],'support_email'=>$row['support_email'],'developer_email'=>$row['developer_email'],'phone'=>$row['phone'],'address'=>$row['address'],'publisher_url'=>$row['publisher_url'],'source_url'=>'https://play.google.com/store/apps/details?id='.rawurlencode($package),'checked_at'=>(int)$row['contacts_checked_at']];
}

/** Optional provider fields may be malformed without invalidating a verified game. */
function v2_prepare_optional_play_contacts(array &$play):int {
 if(!array_key_exists('contacts',$play))return 0;
 try{if(!is_array($play['contacts']))throw new InvalidArgumentException('Invalid contact structure');$play['contacts']=v2_validate_play_contacts($play['contacts']);}
 catch(InvalidArgumentException $error){unset($play['contacts']);return 1;}
 return 0;
}
