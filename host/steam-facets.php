<?php
declare(strict_types=1);
/** Empty named entries are provider placeholders. An all-placeholder collection
 * is unknown, while an explicitly empty collection remains an intentional clear. */
function v2_normalize_steam_facets(array &$record):void {
 foreach(['genres','publishers','categories'] as $key){
  if(!array_key_exists($key,$record))continue;
  $values=$record[$key];
  if(!is_array($values)||!array_is_list($values)||count($values)>1000)throw new InvalidArgumentException('Invalid '.$key);
  $labels=[];
  foreach($values as $label){
   if(!is_string($label)||!preg_match('//u',$label)||mb_strlen($label)>700)throw new InvalidArgumentException('Invalid facet');
   $label=preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u','',$label);
   if($label!=='')$labels[]=$label;
  }
  if($values&&!$labels)unset($record[$key]);else $record[$key]=array_values(array_unique($labels));
 }
}
