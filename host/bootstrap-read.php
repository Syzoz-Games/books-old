<?php
declare(strict_types=1);require_once __DIR__.'/browse.php';
/** Viewer and CSRF remain per-request; no user information enters shared catalog data. */
function v2_catalog_bootstrap(array $params,array $viewer,string $csrf,string $generation):array {
 $out=v2_games($params);$platform=$params['platform']??'all';
 $out['countries']=v2_country_options();$out['categories']=v2_categories($platform);$out['engines']=v2_engines($platform);
 $out['user']=$viewer;$out['csrf']=$csrf;$out['catalog_generation']=$generation;return $out;
}
