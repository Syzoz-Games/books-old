<?php
declare(strict_types=1);
/** Use the authoritative storefront measurement without rewriting separately observed markets. */
function v2_market_effective_us(array $rows, array $canonical): array {
    $scope=$canonical['rating_scope']??null;
    if (($canonical['rating_source'] ?? null) !== 'google_play' || !is_string($scope) || !preg_match('/^[A-Z]{2}$/D',$scope)) return $rows;
    $at = (int)($canonical['rating_checked_at'] ?? 0);
    $score = $canonical['rating'] ?? null;
    $zero = array_key_exists('rating_count', $canonical) && $canonical['rating_count'] !== null && (int)$canonical['rating_count'] === 0;
    $valid = $score !== null && is_numeric($score) && is_finite((float)$score) && (float)$score >= 1 && (float)$score <= 5;
    if ($at <= 0 || (!$valid && !($score === null && $zero))) return $rows;
    foreach ($rows as &$row) {
        if (($row['code'] ?? null) !== $scope) continue;
        if ($at > (int)($row['checked_at'] ?? 0)) {
            $row['rating'] = $valid ? (float)$score : null;
            $row['status'] = $valid ? 'ok' : 'not_rated';
            $row['checked_at'] = $at;
        }
        unset($row);
        return $rows;
    }
    unset($row);
    array_unshift($rows, ['code'=>$scope,'name'=>['US'=>'United States','GB'=>'United Kingdom','BR'=>'Brazil','DE'=>'Germany','IN'=>'India','JP'=>'Japan'][$scope]??$scope,'rating'=>$valid ? (float)$score : null,'status'=>$valid ? 'ok' : 'not_rated','checked_at'=>$at]);
    return $rows;
}
