<?php
declare(strict_types=1);

/** Per-visitor envelope around shared catalog results. Never store identity or CSRF in shared caches. */
function catalog_bootstrap(array $params,array $viewer,string $csrf): array {
    $out=combined_games($params);
    $out['user']=$viewer;$out['csrf']=$csrf;
    $out['categories']=combined_categories($params['platform']??'all');
    $out['engines']=catalog_engines($params['platform']??'all');
    $out['catalog_generation']=catalog_generation();
    return $out;
}

/** A harmless preference hint; the browser verifies it against its actual selected filters. */
function catalog_initial_params(array $request,array $cookies): ?array {
    $value=$request['platform']??$cookies['catalog-platform']??'all';
    if (!is_string($value)) return null;
    $platform=match($value){'mobile','android','ios'=>'mobile','windows','steam','macos','linux'=>'windows','all'=>'all',default=>null};
    if ($platform===null) return null;
    return ['platform'=>$platform,'category'=>'game','order'=>'new_free','q'=>'','from'=>'','to'=>'','page'=>1];
}
