<?php
declare(strict_types=1);require __DIR__.'/steam-facets.php';
$r=['publishers'=>['Rabotiagi games',''],'genres'=>[" Adventure \t",'Adventure'],'categories'=>[]];v2_normalize_steam_facets($r);
if($r!==['publishers'=>['Rabotiagi games'],'genres'=>['Adventure'],'categories'=>[]])throw new LogicException('Publisher placeholder or explicit clear mishandled');
$r=['publishers'=>[''," \t","\u{00a0}"],'categories'=>['Single-player']];v2_normalize_steam_facets($r);
if(isset($r['publishers'])||$r['categories']!==['Single-player'])throw new LogicException('Unknown publisher clears saved value');
foreach([[false],['ok',null],[str_repeat('a',701)],["\xff"]] as $bad){$rejected=false;try{$r=['publishers'=>$bad];v2_normalize_steam_facets($r);}catch(InvalidArgumentException $e){$rejected=true;}if(!$rejected)throw new LogicException('Malformed facet accepted');}
echo json_encode(['ok'=>true,'empty_placeholders_removed'=>true,'all_blank_preserves_saved'=>true,'explicit_empty_clears'=>true,'malformed_rejected'=>true]),PHP_EOL;
