<?php
declare(strict_types=1);

namespace SaaSPreflight\LaravelStatic;

use ParseError;
use PhpToken;

const MIGRATIONS = 'database/migrations';

function migrationSafety(string $old, string $new, Report $report): void
{
    if (!is_dir($new . '/' . MIGRATIONS) && !is_link($new . '/' . MIGRATIONS)) {
        throw new InputError('New project needs a database/migrations directory.');
    }
    $php = static fn (string $path): bool => str_ends_with($path, '.php');
    $oldFiles = listFiles($old, MIGRATIONS, $php, $report, 'old');
    $newFiles = listFiles($new, MIGRATIONS, $php, $report, 'new');
    $oldPaths = array_fill_keys($oldFiles, true);
    $newPaths = array_fill_keys($newFiles, true);
    $removedContents = [];
    foreach (array_diff($oldFiles, $newFiles) as $path) {
        $report->add('unknown', 'MIGRATION_HISTORY_REMOVED', $path, data: ['side' => 'old']);
        $text = source($old, $path, $report, 'old');
        if ($text !== null) {
            $removedContents[hash('sha256', $text)] = true;
        }
    }
    $operations = [];
    foreach ($newFiles as $path) {
        // Load changed migration source as data, never through require/include.
        $text = source($new, $path, $report, 'new');
        if ($text === null) {
            continue;
        }
        $report->scanned('new_migration_files');
        if (isset($oldPaths[$path])) {
            $before = source($old, $path, $report, 'old');
            if ($before !== null && $before !== $text) {
                $report->add('unknown', 'MIGRATION_HISTORY_CHANGED', $path, data: ['side' => 'new']);
            }
            continue;
        }
        if (isset($removedContents[hash('sha256', $text)])) {
            $report->add('unknown', 'MIGRATION_HISTORY_MOVED', $path, data: ['side' => 'new']);
            continue;
        }
        $operations = [...$operations, ...migrationOperations($text, $path, $report)];
    }
    if ($operations === []) {
        return;
    }
    $references = oldReferences($old, $report);
    foreach ($operations as $operation) {
        $sites = $references[$operation['table']][$operation['column']] ?? [];
        $code = $sites === [] ? 'MIGRATION_UNMATCHED_OPERATION' : 'MIGRATION_BREAKS_OLD_REFERENCE';
        $severity = $sites === [] ? 'unknown' : 'error';
        $report->add($severity, $code, $operation['path'], $operation['line'], [
            'side' => 'new',
            'operation' => $operation['operation'],
            'table' => $operation['table'],
            'column' => $operation['column'],
            'references' => $sites,
        ]);
    }
}

function migrationOperations(string $source, string $path, Report $report): array
{
    try {
        $tokens = phpTokens($source);
    } catch (ParseError) {
        $report->add('unknown', 'PHP_PARSE_ERROR', $path, data: ['side' => 'new']);
        return [];
    }
    $up = methodBody($tokens, 'up');
    if ($up === null) {
        $report->add('unknown', 'MIGRATION_UP_UNRESOLVED', $path, data: ['side' => 'new']);
        return [];
    }
    $operations = [];
    foreach ($up as $index => $token) {
        if (facade($token, 'DB') && tokenText($up, $index + 1) === '::'
            && in_array(strtolower(tokenText($up, $index + 2)), ['statement', 'unprepared', 'affectingstatement'], true)) {
            $report->add('unknown', 'MIGRATION_RAW_SQL', $path, $token->line, ['side' => 'new']);
        }
        if (!facade($token, 'Schema') || tokenText($up, $index + 1) !== '::') {
            continue;
        }
        $method = strtolower(tokenText($up, $index + 2));
        if (in_array($method, ['drop', 'dropifexists', 'rename', 'connection'], true)) {
            $report->add('unknown', 'MIGRATION_UNRESOLVED_OPERATION', $path, $token->line, ['side' => 'new']);
            continue;
        }
        if ($method !== 'table' || tokenText($up, $index + 3) !== '(') {
            continue;
        }
        $end = closing($up, $index + 3);
        $args = $end !== null ? arguments($up, $index + 3, $end) : [];
        $table = tableIdentifier(literal($args[0] ?? []));
        $callback = $table !== null && count($args) === 2 ? blueprintCallback($args[1]) : null;
        if ($callback === null) {
            $report->add('unknown', 'MIGRATION_UNRESOLVED_OPERATION', $path, $token->line, ['side' => 'new']);
            continue;
        }
        [$variable, $body] = $callback;
        foreach ($body as $at => $receiver) {
            if ($receiver->id !== T_VARIABLE || $receiver->text !== $variable
                || tokenText($body, $at + 1) !== '->' || tokenText($body, $at + 3) !== '(') {
                continue;
            }
            $op = strtolower(tokenText($body, $at + 2));
            if (!in_array($op, ['dropcolumn', 'renamecolumn'], true)) {
                continue;
            }
            $stop = closing($body, $at + 3);
            $values = $stop !== null ? arguments($body, $at + 3, $stop) : [];
            $columns = mutationColumns($op, $values);
            if ($columns === null) {
                $report->add('unknown', 'MIGRATION_UNRESOLVED_OPERATION', $path, $receiver->line, ['side' => 'new']);
                continue;
            }
            foreach ($columns as $column) {
                $operations[] = [
                    'operation' => $op === 'dropcolumn' ? 'dropColumn' : 'renameColumn',
                    'table' => $table, 'column' => $column, 'path' => $path, 'line' => $receiver->line,
                ];
            }
        }
    }
    return $operations;
}

function methodBody(array $tokens, string $name): ?array
{
    foreach ($tokens as $index => $token) {
        if ($token->id !== T_FUNCTION || strtolower(tokenText($tokens, $index + 1)) !== $name) {
            continue;
        }
        $end = closing($tokens, $index + 2);
        if ($end === null) {
            return null;
        }
        for ($at = $end + 1; isset($tokens[$at]) && $tokens[$at]->text !== ';'; $at++) {
            if ($tokens[$at]->text === '{') {
                $close = closing($tokens, $at);
                return $close !== null ? array_slice($tokens, $at + 1, $close - $at - 1) : null;
            }
        }
    }
    return null;
}

function facade(PhpToken $token, string $name): bool
{
    return in_array($token->id, [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)
        && in_array(strtolower(ltrim($token->text, '\\')), [
            strtolower($name), 'illuminate\\support\\facades\\' . strtolower($name),
        ], true);
}

function tableIdentifier(?string $value): ?string
{
    return tagIdentifier($value) === null ? null : $value;
}

function blueprintCallback(array $tokens): ?array
{
    $start = tokenText($tokens, 0) === 'static' ? 1 : 0;
    if (($tokens[$start]->id ?? null) !== T_FUNCTION || tokenText($tokens, $start + 1) !== '(') {
        return null;
    }
    $end = closing($tokens, $start + 1);
    if ($end === null) {
        return null;
    }
    $params = arguments($tokens, $start + 1, $end);
    $arg = $params[0] ?? [];
    $variable = $arg[array_key_last($arg)] ?? null;
    if (count($params) !== 1 || $variable === null || $variable->id !== T_VARIABLE) {
        return null;
    }
    for ($index = $end + 1, $length = count($tokens); $index < $length; $index++) {
        if (tokenText($tokens, $index) === '{') {
            $close = closing($tokens, $index);
            return $close === $length - 1
                ? [$variable->text, array_slice($tokens, $index + 1, $close - $index - 1)] : null;
        }
    }
    return null;
}

function mutationColumns(string $op, array $args): ?array
{
    if ($args === []) {
        return null;
    }
    if ($op === 'renamecolumn') {
        return count($args) === 2 && tagIdentifier(literal($args[0])) !== null
            && tagIdentifier(literal($args[1])) !== null ? [tagIdentifier(literal($args[0]))] : null;
    }
    if (count($args) === 1 && ($bounds = arrayBounds($args[0])) !== null) {
        $args = arguments($args[0], ...$bounds);
    }
    $columns = array_map(static fn (array $argument): ?string => tagIdentifier(literal($argument)), $args);
    return $columns !== [] && !in_array(null, $columns, true) ? array_values(array_unique($columns)) : null;
}

function oldReferences(string $root, Report $report): array
{
    $accept = static fn (string $path): bool => str_ends_with($path, '.php') && !str_ends_with($path, '.blade.php');
    $references = [];
    foreach (['app', 'routes'] as $directory) {
        foreach (listFiles($root, $directory, $accept, $report, 'old') as $path) {
            $code = source($root, $path, $report, 'old');
            if ($code === null) {
                continue;
            }
            $report->scanned('old_application_files');
            try {
                $tokens = phpTokens($code);
            } catch (ParseError) {
                $report->add('unknown', 'PHP_PARSE_ERROR', $path, data: ['side' => 'old']);
                continue;
            }
            foreach ($tokens as $index => $token) {
                if (!facade($token, 'DB') || tokenText($tokens, $index + 1) !== '::'
                    || strtolower(tokenText($tokens, $index + 2)) !== 'table' || tokenText($tokens, $index + 3) !== '(') {
                    continue;
                }
                $end = closing($tokens, $index + 3);
                if ($end === null) {
                    continue;
                }
                $args = arguments($tokens, $index + 3, $end);
                $table = count($args) === 1 ? tableIdentifier(literal($args[0])) : null;
                if ($table === null) {
                    continue;
                }
                foreach (queryColumns($tokens, $end + 1, $table) as [$column, $line]) {
                    $key = "$path:$line";
                    $references[$table][$column][$key] = ['path' => $path, 'line' => $line];
                }
            }
        }
    }
    foreach ($references as &$columns) {
        foreach ($columns as &$sites) {
            $sites = array_values($sites);
        }
        unset($sites);
    }
    unset($columns);
    return $references;
}

function queryColumns(array $tokens, int $at, string $table): array
{
    $candidates = [];
    $qualifiedOnly = false;
    while (tokenText($tokens, $at) === '->' && tokenText($tokens, $at + 2) === '(') {
        $end = closing($tokens, $at + 2);
        if ($end === null) {
            break;
        }
        $method = strtolower(tokenText($tokens, $at + 1));
        $params = arguments($tokens, $at + 2, $end);
        if (str_contains($method, 'join') || in_array($method, ['from', 'fromraw', 'fromsub'], true)) {
            $qualifiedOnly = true;
        }
        foreach (columnOperands($method, $params) as $argument) {
            $value = literal($argument);
            if ($value !== null) {
                $candidates[] = [$value, $argument[0]->line];
            }
        }
        if (in_array($method, [
            'get', 'first', 'firstorfail', 'sole', 'find', 'findorfail', 'cursor', 'lazy', 'lazybyid', 'lazybyiddesc',
            'paginate', 'simplepaginate', 'cursorpaginate', 'pluck', 'value', 'solevalue', 'rawvalue', 'implode',
            'exists', 'doesntexist', 'count', 'min', 'max', 'sum', 'avg', 'average',
            'insert', 'insertgetid', 'insertorignore', 'upsert', 'update', 'updateorinsert',
            'increment', 'decrement', 'delete', 'truncate',
        ], true)) {
            break;
        }
        $at = $end + 1;
    }
    $out = [];
    foreach ($candidates as [$value, $line]) {
        if (str_contains($value, '.')) {
            [$qualifier, $value] = explode('.', $value, 2);
            if ($qualifier !== $table) {
                continue;
            }
        } elseif ($qualifiedOnly) {
            continue;
        }
        if (($column = tagIdentifier($value)) !== null) {
            $out[] = [$column, $line];
        }
    }
    return $out;
}

function columnOperands(string $method, array $params): array
{
    if (in_array($method, ['get', 'first', 'firstorfail', 'sole'], true)) {
        $params = array_slice($params, 0, 1);
    }
    if (in_array($method, ['select', 'addselect', 'groupby', 'pluck', 'get', 'first', 'firstorfail', 'sole'], true)) {
        if (count($params) === 1 && ($bounds = arrayBounds($params[0])) !== null) {
            return arguments($params[0], ...$bounds);
        }
        return $params;
    }
    if (in_array($method, ['where', 'orwhere', 'wherenull', 'wherenotnull', 'wherein', 'wherenotin',
        'orderby', 'value', 'increment', 'decrement', 'sum', 'min', 'max', 'avg'], true)) {
        return array_slice($params, 0, 1);
    }
    if (in_array($method, ['update', 'insert'], true) && isset($params[0]) && ($bounds = arrayBounds($params[0])) !== null) {
        $pairs = arguments($params[0], ...$bounds);
        $keys = [];
        foreach ($pairs as $pair) {
            if (tokenText($pair, 1) === '=>') {
                $keys[] = array_slice($pair, 0, 1);
            }
        }
        return $keys;
    }
    return [];
}
