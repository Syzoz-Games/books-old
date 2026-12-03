<?php
declare(strict_types=1);
/** Canonical database rating observation. Zero reviews is valid; absent data is no update. */
function v2_steam_rating_fields(array $row):?array {
 if(($row['rating_count']??null)!==0)return steam_rating_fields($row);
 if(!array_key_exists('rating',$row)||$row['rating']!==null||!in_array($row['rating_source']??null,['steamspy_reviews','steam_reviews','steam_store_summary'],true)||!is_int($row['rating_checked_at']??null)||$row['rating_checked_at']<1063324800||$row['rating_checked_at']>time()+300)throw new InvalidArgumentException('Invalid zero-review observation');
 return [null,0,$row['rating_source'],$row['rating_checked_at']];
}
