<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
/** One bounded, resumable migration chunk. Run before deploying new range writers. */
function v2_copy_legacy_iap_ranges(PDO $d,int $after=0,int $limit=1000):array {
 if($after<0||$limit<1||$limit>5000)throw new InvalidArgumentException('Invalid copy bounds');
 $q=$d->prepare('SELECT game_id FROM apk_details WHERE game_id>? ORDER BY game_id LIMIT '.$limit);$q->execute([$after]);$ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
 if(!$ids)return ['done'=>true,'after'=>$after,'scanned'=>0,'copied'=>0];
 $last=end($ids);
 // Preserve already canonical values and never migrate contradictory disabled ranges.
 $q=$d->prepare("UPDATE apk_details a JOIN game_commerce c ON c.game_id=a.game_id SET c.iap_range=a.iap_range WHERE a.game_id>? AND a.game_id<=? AND c.iap=1 AND c.iap_range IS NULL AND a.iap_range IS NOT NULL AND TRIM(a.iap_range)<>'' AND OCTET_LENGTH(a.iap_range)<=8192");$q->execute([$after,$last]);
 return ['done'=>false,'after'=>$last,'scanned'=>count($ids),'copied'=>$q->rowCount()];
}
if(PHP_SAPI==='cli'&&realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){$after=$argv[1]??'0';if(!ctype_digit($after))throw new InvalidArgumentException('Pass the prior after cursor');echo json_encode(v2_copy_legacy_iap_ranges(catalog_v2_db(),(int)$after),JSON_THROW_ON_ERROR),PHP_EOL;}
