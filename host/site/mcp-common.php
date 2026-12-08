<?php
declare(strict_types=1);
/** Read-only MCP boundary. Loading schemas must never open the catalog database. */
function mcp_home(): string {
    if (PHP_SAPI === 'cli' && ($home = getenv('SYZOZ_MCP_HOME'))) return rtrim($home, '/');
    return dirname(__DIR__, 2);
}
function mcp_db(): PDO {
    require_once mcp_home().'/catalog-migration/bootstrap.php';
    $db = catalog_v2_db();
    static $bounded = false;
    if (!$bounded) {
        // A request cannot monopolize the shared host with an unbounded SQL statement.
        $db->exec('SET SESSION max_statement_time=8');
        $bounded = true;
    }
    return $db;
}
function mcp_validate_value(mixed $value, array $schema): bool {
    switch ($schema['type'] ?? '') {
        case 'object':
            if (!is_object($value)) return false;
            $values = get_object_vars($value);
            $properties = (array)($schema['properties'] ?? []);
            foreach ($schema['required'] ?? [] as $key) if (!array_key_exists($key, $values)) return false;
            foreach ($values as $key => $item) {
                if (!isset($properties[$key])) return false;
                if (!mcp_validate_value($item, $properties[$key])) return false;
            }
            break;
        case 'string':
            if (!is_string($value) || !preg_match('//u', $value)) return false;
            $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : preg_match_all('/./us', $value);
            if ($length < ($schema['minLength'] ?? 0) || $length > ($schema['maxLength'] ?? 1000)) return false;
            break;
        case 'integer':
            if (!is_int($value) || $value < ($schema['minimum'] ?? PHP_INT_MIN) || $value > ($schema['maximum'] ?? PHP_INT_MAX)) return false;
            break;
        case 'number':
            if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value) || $value < ($schema['minimum'] ?? -INF) || $value > ($schema['maximum'] ?? INF)) return false;
            break;
        case 'boolean':
            if (!is_bool($value)) return false;
            break;
        case 'array':
            if (!is_array($value) || !array_is_list($value) || count($value) < ($schema['minItems'] ?? 0) || count($value) > ($schema['maxItems'] ?? 100)) return false;
            foreach ($value as $item) if (!mcp_validate_value($item, $schema['items'] ?? [])) return false;
            if (!empty($schema['uniqueItems']) && count(array_unique(array_map('serialize', $value))) !== count($value)) return false;
            break;
        default: return false;
    }
    return !isset($schema['enum']) || in_array($value, $schema['enum'], true);
}
function mcp_validate(object $args, array $schema): bool { return mcp_validate_value($args, $schema); }
function mcp_tool_registry(): array {
    static $registry;
    if ($registry !== null) return $registry;
    $registry = [];
    foreach (['catalog', 'analytics', 'discovery', 'research', 'niche'] as $module) {
        require_once __DIR__.'/mcp-'.$module.'-tools.php';
        $definitions = 'mcp_'.$module.'_tool_definitions';
        foreach ($definitions() as $tool) {
            $name = $tool['name'];
            if (isset($registry[$name])) throw new LogicException('Duplicate MCP tool registration.');
            $tool['inputSchema']['type'] = 'object';
            $tool['inputSchema']['additionalProperties'] = false;
            if (empty($tool['inputSchema']['properties'])) $tool['inputSchema']['properties'] = (object)[];
            $tool['annotations'] = ['readOnlyHint'=>true, 'destructiveHint'=>false, 'idempotentHint'=>true, 'openWorldHint'=>false];
            $security = [['type'=>'oauth2', 'scopes'=>['catalog:read']]];
            $tool['securitySchemes'] = $security;
            $tool['_meta']['securitySchemes'] = $security;
            $registry[$name] = ['definition'=>$tool, 'handler'=>'mcp_'.$module.'_call_tool'];
        }
    }
    return $registry;
}
function mcp_tool_definitions(): array { return array_column(mcp_tool_registry(), 'definition'); }
function mcp_dispatch_tool(string $name, array $args): array {
    $entry = mcp_tool_registry()[$name] ?? null;
    if (!$entry || !mcp_validate((object)$args, $entry['definition']['inputSchema'])) throw new InvalidArgumentException('Unknown tool or invalid arguments.');
    mcp_db();
    return ($entry['handler'])($name, $args);
}
