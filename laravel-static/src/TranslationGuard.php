<?php
declare(strict_types=1);

namespace SaaSPreflight\LaravelStatic;

use JsonException;
use ParseError;
use PhpToken;
use stdClass;

function translationGuard(string $root, string $base, string $locale, string $browser, ?string $lang, Report $report): void
{
    foreach ([$base, $locale] as $language) {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $language)) {
            throw new InputError('Provide valid locale identifiers.');
        }
    }
    if ($base === $locale) {
        throw new InputError('Base and comparison locale must differ.');
    }
    $browser = relativePath($browser);
    $lang = $lang !== null ? relativePath($lang) : (is_dir($root . '/lang') ? 'lang' : 'resources/lang');
    $langPath = localEntry($root, $lang);
    if ($langPath === null || !is_dir($langPath)) {
        throw new InputError('Translation catalogue directory is missing or inaccessible.');
    }
    $baseCatalogue = catalogue($root, $lang, $base, $report);
    $otherCatalogue = catalogue($root, $lang, $locale, $report);
    $web = browserCatalogue($root, $browser, [$base, $locale], $report);
    foreach ($baseCatalogue['entries'] as $key => $line) {
        if (!isset($otherCatalogue['entries'][$key])) {
            if (!catalogueUnknown($otherCatalogue, (string) $key)) {
                $report->add('error', 'TRANSLATION_MISSING_LOCALE', $line['path'], $line['line'], [
                    'key' => (string) $key, 'locale' => $locale,
                ]);
            }
            continue;
        }
        $target = $otherCatalogue['entries'][$key];
        checkPlaceholders($line['text'], $target['text'], $target['path'], $target['line'], (string) $key, $locale, 'locale', $report);
    }
    if ($web !== null) {
        foreach ([$base => $baseCatalogue, $locale => $otherCatalogue] as $language => $catalogue) {
            foreach ($web[$language] as $key => $value) {
                if (isset($catalogue['entries'][$key])) {
                    checkPlaceholders($catalogue['entries'][$key]['text'], $value, $browser, 1, (string) $key, $language, 'browser', $report);
                }
            }
        }
    }
    foreach (translationSourceCalls($root, $report) as $call) {
        $report->scanned('translation_calls');
        $key = $call['key'];
        if ($key === null) {
            $report->add('unknown', 'TRANSLATION_DYNAMIC_CALL', $call['path'], $call['line']);
            continue;
        }
        $line = $baseCatalogue['entries'][$key] ?? null;
        if ($line === null) {
            if (str_contains($key, '::')) {
                $report->add('unknown', 'TRANSLATION_NAMESPACED_KEY', $call['path'], $call['line'], ['key' => $key]);
            } elseif (!catalogueUnknown($baseCatalogue, $key)) {
                $report->add('error', 'TRANSLATION_MISSING_SOURCE', $call['path'], $call['line'], ['key' => $key]);
            }
            continue;
        }
        if ($web !== null && $call['surface'] === 'js') {
            foreach ([$base => $baseCatalogue, $locale => $otherCatalogue] as $language => $catalogue) {
                if (isset($catalogue['entries'][$key]) && !isset($web[$language][$key])) {
                    $report->add('error', 'TRANSLATION_MISSING_BROWSER', $call['path'], $call['line'], [
                        'key' => $key, 'locale' => $language, 'browser_path' => $browser,
                    ]);
                }
            }
        }
        $expected = array_unique(array_merge(
            placeholders($line['text']),
            placeholders($otherCatalogue['entries'][$key]['text'] ?? '')
        ));
        if ($expected === []) {
            continue;
        }
        $replacements = replacementKeys($call['replacements'], $call['surface'] === 'js');
        if ($replacements === null) {
            $report->add('unknown', 'TRANSLATION_DYNAMIC_REPLACEMENTS', $call['path'], $call['line'], ['key' => $key]);
            continue;
        }
        $available = [];
        foreach ($replacements as $replacement) {
            array_push($available, $replacement, ucfirst($replacement), strtoupper($replacement));
        }
        $missing = array_values(array_diff($expected, $available));
        if ($missing !== []) {
            $report->add('error', 'TRANSLATION_CALL_MISSING_REPLACEMENT', $call['path'], $call['line'], [
                'key' => $key, 'missing' => $missing,
            ]);
        }
    }
}

function placeholders(string $text): array
{
    preg_match_all('/(?<![A-Za-z0-9_:]):([A-Za-z_][A-Za-z0-9_]*)/', $text, $matches);
    $values = array_values(array_unique($matches[1]));
    sort($values, SORT_STRING);
    return $values;
}

function checkPlaceholders(
    string $expected, string $actual, string $path, int $line, string $key, string $locale, string $surface, Report $report
): void {
    $source = placeholders($expected);
    $target = placeholders($actual);
    if (hasUnmatchedPlaceholders($source, $target) || hasUnmatchedPlaceholders($target, $source)) {
        $report->add('error', 'TRANSLATION_PLACEHOLDER_DRIFT', $path, $line, [
            'key' => $key, 'locale' => $locale, 'surface' => $surface, 'expected' => $source, 'actual' => $target,
        ]);
    }
}

function hasUnmatchedPlaceholders(array $expected, array $actual): bool
{
    foreach ($expected as $word) {
        foreach ($actual as $candidate) {
            if (lcfirst($word) === lcfirst($candidate)
                || strtoupper($word) === $candidate || $word === strtoupper($candidate)) {
                continue 2;
            }
        }
        return true;
    }
    return false;
}

function catalogue(string $root, string $dir, string $locale, Report $report): array
{
    $record = ['entries' => [], 'blocked' => []];
    $json = "$dir/$locale.json";
    if (file_exists($root . '/' . $json) || is_link($root . '/' . $json)) {
        $data = readJson($root, $json, $report, 'locale');
        if ($data === null) {
            $record['blocked'][''] = true;
        } else {
            $report->scanned('localization_files');
            foreach (get_object_vars($data) as $key => $value) {
                if (is_string($value)) {
                    catalogueEntry($record, (string) $key, $value, $json, 1, $locale, $report);
                } else {
                    blockCatalogue($record, (string) $key, $json, 1, $locale, $report);
                }
            }
        }
    }
    $prefix = "$dir/$locale";
    $phpFiles = listFiles($root, $prefix, static fn ($path) => str_ends_with($path, '.php'), $report, 'locale');
    foreach ($phpFiles as $path) {
        $group = substr($path, strlen($prefix) + 1, -4);
        $text = source($root, $path, $report, 'locale');
        if ($text === null) {
            $record['blocked'][$group] = true;
            continue;
        }
        $report->scanned('localization_files');
        try {
            $tokens = phpTokens($text);
        } catch (ParseError) {
            blockCatalogue($record, $group, $path, 1, $locale, $report);
            continue;
        }
        if (($tokens[0]->id ?? null) === T_DECLARE && ($end = closing($tokens, 1)) !== null
            && tokenText($tokens, $end + 1) === ';') {
            $tokens = array_slice($tokens, $end + 2);
        }
        if (($tokens[0]->id ?? null) !== T_RETURN || tokenText($tokens, count($tokens) - 1) !== ';') {
            blockCatalogue($record, $group, $path, 1, $locale, $report);
            continue;
        }
        catalogueArray(array_slice($tokens, 1, -1), $record, $group, $path, $locale, $report);
    }
    $localePath = localEntry($root, $prefix);
    if ($phpFiles === [] && ($localePath === null || !is_dir($localePath) || !is_readable($localePath))
        && $record['entries'] === []) {
        $record['blocked'][''] = true;
        $report->add('unknown', 'TRANSLATION_CATALOGUE_UNAVAILABLE', $prefix, data: ['locale' => $locale]);
    }
    foreach (array_keys($record['entries']) as $key) {
        if (catalogueUnknown($record, (string) $key)) {
            unset($record['entries'][$key]);
        }
    }
    return $record;
}

function catalogueArray(
    array $tokens, array &$record, string $prefix, string $path, string $locale, Report $report, int $depth = 0
): void {
    $bounds = $depth < 64 ? arrayBounds($tokens) : null;
    if ($bounds === null) {
        blockCatalogue($record, $prefix, $path, $tokens[0]->line ?? 1, $locale, $report);
        return;
    }
    foreach (arguments($tokens, ...$bounds) as $pair) {
        $key = literal(array_slice($pair, 0, 1));
        $line = $pair[0]->line ?? 1;
        if ($key === null || tokenText($pair, 1) !== '=>') {
            blockCatalogue($record, $prefix, $path, $line, $locale, $report);
            continue;
        }
        $full = "$prefix.$key";
        $value = array_slice($pair, 2);
        $text = literal($value);
        if ($text !== null) {
            catalogueEntry($record, $full, $text, $path, $line, $locale, $report);
        } else {
            catalogueArray($value, $record, $full, $path, $locale, $report, $depth + 1);
        }
    }
}

function catalogueEntry(array &$record, string $key, string $text, string $path, int $line, string $locale, Report $report): void
{
    if (isset($record['entries'][$key]) || isset($record['blocked'][$key])) {
        unset($record['entries'][$key]);
        $record['blocked'][$key] = true;
        $report->add('unknown', 'TRANSLATION_AMBIGUOUS_KEY', $path, $line, ['key' => $key, 'locale' => $locale]);
        return;
    }
    $record['entries'][$key] = ['text' => $text, 'path' => $path, 'line' => $line];
}

function blockCatalogue(array &$record, string $prefix, string $path, int $line, string $locale, Report $report): void
{
    $record['blocked'][$prefix] = true;
    $report->add('unknown', 'TRANSLATION_DYNAMIC_CATALOGUE', $path, $line, ['locale' => $locale]);
}

function catalogueUnknown(array $record, string $key): bool
{
    foreach ($record['blocked'] as $prefix => $_) {
        if ($prefix === '' || $key === (string) $prefix || str_starts_with($key, "$prefix.")) {
            return true;
        }
    }
    return false;
}

function readJson(string $root, string $path, Report $report, string $surface): ?stdClass
{
    $input = source($root, $path, $report, $surface);
    if ($input === null) {
        return null;
    }
    try {
        $decoded = json_decode($input, flags: JSON_THROW_ON_ERROR, depth: 64);
        if ($decoded instanceof stdClass) {
            return $decoded;
        }
    } catch (JsonException) {
        // Input-only parsing. Report the relative file without echoing source content.
    }
    $report->add('unknown', 'TRANSLATION_INVALID_JSON', $path, data: ['surface' => $surface]);
    return null;
}

function browserCatalogue(string $root, string $path, array $locales, Report $report): ?array
{
    $json = readJson($root, $path, $report, 'browser');
    if ($json === null) {
        return null;
    }
    $report->scanned('browser_catalogues');
    $out = [];
    foreach ($locales as $locale) {
        $data = $json->$locale ?? null;
        $out[$locale] = [];
        if (!$data instanceof stdClass || !flattenBrowser($data, '', $out[$locale])) {
            $report->add('unknown', 'TRANSLATION_INVALID_BROWSER_SHAPE', $path, data: ['locale' => $locale]);
            return null;
        }
    }
    return $out;
}

function flattenBrowser(stdClass $object, string $prefix, array &$out): bool
{
    foreach (get_object_vars($object) as $key => $value) {
        $full = $prefix === '' ? (string) $key : "$prefix.$key";
        if ($value instanceof stdClass) {
            if (!flattenBrowser($value, $full, $out)) {
                return false;
            }
        } elseif (!is_string($value) || isset($out[$full])) {
            return false;
        } else {
            $out[$full] = $value;
        }
    }
    return true;
}

function translationSourceCalls(string $root, Report $report): iterable
{
    $sources = [
        'app' => ['php', '.php'],
        'routes' => ['php', '.php'],
        'resources/views' => ['blade', '.blade.php'],
        'resources/js' => ['js', ''],
    ];
    foreach ($sources as $dir => [$surface, $extension]) {
        $accept = $surface === 'js'
            ? static fn (string $path): bool => preg_match('/\.(?:js|jsx|ts|tsx|mjs|cjs)$/D', $path) === 1
            : static fn (string $path): bool => str_ends_with($path, $extension);
        foreach (listFiles($root, $dir, $accept, $report, $surface) as $path) {
            $code = source($root, $path, $report, $surface);
            if ($code === null) {
                continue;
            }
            $report->scanned($surface . '_source_files');
            if ($surface === 'blade') {
                yield from bladeCalls($code, $path, $report);
                continue;
            }
            try {
                $tokens = $surface === 'js' ? jsTokens($code) : phpTokens($code);
            } catch (ParseError) {
                $report->add('unknown', 'PHP_PARSE_ERROR', $path, data: ['side' => $surface]);
                continue;
            }
            if ($tokens === null) {
                $report->add('unknown', 'TRANSLATION_JS_UNSUPPORTED_SYNTAX', $path);
                continue;
            }
            yield from callsInTokens($tokens, $path, $surface);
        }
    }
}

function bladeCalls(string $code, string $path, Report $report): iterable
{
    $mask = static fn (array $m): string => preg_replace('/[^\r\n]/', ' ', $m[0]);
    $code = preg_replace_callback('/\{\{--.*?--\}\}|@verbatim\b.*?@endverbatim/s', $mask, $code) ?? $code;
    preg_match_all('~(?<!@)\{\{(?![-])(.*?)\}\}|(?<!@)\{!!(.*?)!!\}|(?<!@)@php\b(.*?)@endphp~s', $code, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    $ranges = [];
    foreach ($blocks as $block) {
        $ranges[] = [$block[0][1], $block[0][1] + strlen($block[0][0])];
        foreach (array_slice($block, 1) as [$fragment, $offset]) {
            if ($offset >= 0) {
                yield from callsInTokens(phpTokens('<?php ' . $fragment, false), $path, 'blade', substr_count(substr($code, 0, $offset), "\n"));
            }
        }
    }
    preg_match_all('/(?<!@)@lang\s*\(/', $code, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as [$directive, $at]) {
        foreach ($ranges as [$start, $end]) {
            if ($at >= $start && $at < $end) {
                continue 2;
            }
        }
        $remaining = substr($code, $at + strlen($directive), 8192);
        $tokens = phpTokens('<?php __(' . $remaining, false);
        $end = closing($tokens, 1);
        if ($end !== null) {
            yield from callsInTokens(array_slice($tokens, 0, $end + 1), $path, 'blade', substr_count(substr($code, 0, $at), "\n"));
        } else {
            $report->add('unknown', 'TRANSLATION_BLADE_UNRESOLVED', $path, substr_count(substr($code, 0, $at), "\n") + 1);
        }
    }
}

function callsInTokens(array $tokens, string $path, string $surface, int $lineOffset = 0): iterable
{
    foreach ($tokens as $index => $token) {
        $name = ltrim($token->text, '\\');
        if (!in_array($token->id, [T_STRING, T_NAME_FULLY_QUALIFIED], true)
            || !in_array($surface === 'js' ? $name : strtolower($name), ['__', 'trans'], true)
            || tokenText($tokens, $index + 1) !== '('
            || in_array(tokenText($tokens, $index - 1), ['->', '?->', '::', '.', '?.', 'function', 'new'], true)) {
            continue;
        }
        $end = closing($tokens, $index + 1);
        $args = $end !== null ? arguments($tokens, $index + 1, $end) : [];
        yield [
            'path' => $path, 'line' => $lineOffset + $token->line, 'surface' => $surface,
            'key' => literal($args[0] ?? [], $surface === 'js'), 'replacements' => $args[1] ?? [],
        ];
    }
}

function replacementKeys(array $tokens, bool $js): ?array
{
    if ($tokens === []) {
        return [];
    }
    if ($js) {
        if (tokenText($tokens, 0) !== '{' || closing($tokens, 0) !== count($tokens) - 1) {
            return null;
        }
        $bounds = [0, count($tokens) - 1];
    } else {
        $bounds = arrayBounds($tokens);
        if ($bounds === null) {
            return null;
        }
    }
    $keys = [];
    foreach (arguments($tokens, ...$bounds) as $member) {
        $part = array_slice($member, 0, 1);
        $key = literal($part, $js);
        if ($key === null && $js && ($part[0]->id ?? null) === T_STRING) {
            $key = $part[0]->text;
        }
        if ($key === null || (!($js && count($member) === 1 && $part[0]->id === T_STRING)
                && tokenText($member, 1) !== ($js ? ':' : '=>'))) {
            return null;
        }
        $keys[] = $key;
    }
    return $keys;
}

/** Tokenize the supported JavaScript subset without evaluating source. */
function jsTokens(string $code): ?array
{
    $pattern = <<<'REGEX'
~\G(?:
   (?<gap>\s+|//[^\r\n]*|/\*(?:[^*]|\*(?!/))*\*/)
 | (?<quoted> "(?:\\[^\r\n]|[^"\\\r\n])*" | '(?:\\[^\r\n]|[^'\\\r\n])*' )
 | (?<template> \x60(?:\\[\s\S]|[^\x60\\])*\x60 )
 | (?<word> [a-zA-Z_$][a-zA-Z_0-9$]* )
 | (?<op> \?\.|=>|[\x21-\x7e] )
)~x
REGEX;
    $out = [];
    $line = 1;
    for ($at = 0, $size = strlen($code); $at < $size; $at += strlen($text)) {
        if (!preg_match($pattern, $code, $m, PREG_UNMATCHED_AS_NULL, $at)) {
            return null;
        }
        $text = $m[0];
        if ($m['gap'] === null) {
            $last = $out === [] ? '' : $out[array_key_last($out)]->text;
            if ($text === '/' && $last === '<') {
                // JSX close tags require JSX parsing. This scanner cannot classify them safely.
                return null;
            }
            if ($text === '/') {
                if (!in_array($last, ['', '=', '(', '[', '{', ',', ':', ';', 'return', '=>', '!'], true)
                    || !preg_match('~\G/(?:\\\\.|\[(?:\\\\.|[^\]\\\\\r\n])*\]|[^/\\\\\r\n\[])+/[a-z]*~', $code, $regex, 0, $at)) {
                    return null;
                }
                $text = $regex[0];
                $kind = T_VARIABLE;
            } elseif ($m['template'] !== null) {
                if (str_contains($text, '${')) {
                    return null;
                }
                $kind = T_VARIABLE;
            } elseif ($m['quoted'] !== null) {
                $kind = T_CONSTANT_ENCAPSED_STRING;
            } elseif ($m['word'] !== null) {
                $kind = T_STRING;
            } elseif (in_array($text, ["'", '"', chr(96)], true)) {
                return null;
            } else {
                $kind = T_BAD_CHARACTER;
            }
            $out[] = new PhpToken($kind, $text, $line, $at);
        }
        $line += substr_count($text, "\n");
    }
    return $out;
}
