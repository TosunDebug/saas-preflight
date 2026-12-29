<?php
declare(strict_types=1);

namespace SaaSPreflight\LaravelStatic;

use DirectoryIterator;
use PhpToken;
use RuntimeException;

const VERSION = '0.1.0-alpha.1';
const MAX_FILE_BYTES = 2 * 1024 * 1024;

final class InputError extends RuntimeException
{
}

final class Report
{
    public array $findings = [];
    public array $scanned = [];

    public function __construct(public readonly string $check)
    {
    }

    public function add(string $severity, string $code, string $path, int $line = 1, array $data = []): void
    {
        $entry = ['severity' => $severity, 'code' => $code, 'path' => $path, 'line' => $line, ...$data];
        $this->findings[serialize($entry)] = $entry;
    }

    public function scanned(string $kind): void
    {
        $this->scanned[$kind] = ($this->scanned[$kind] ?? 0) + 1;
    }

    public function result(): array
    {
        $findings = array_values($this->findings);
        usort($findings, static fn (array $a, array $b): int =>
            [$a['path'], $a['line'], $a['code'], serialize($a)] <=>
            [$b['path'], $b['line'], $b['code'], serialize($b)]
        );
        $errors = count(array_filter($findings, static fn (array $entry): bool => $entry['severity'] === 'error'));
        $unknown = count($findings) - $errors;
        ksort($this->scanned);
        return [
            'schema_version' => 1,
            'version' => VERSION,
            'check' => $this->check,
            'status' => $errors > 0 ? 'findings' : ($unknown > 0 ? 'unknown' : 'pass'),
            'summary' => ['errors' => $errors, 'unknown' => $unknown, 'scanned' => $this->scanned],
            'findings' => $findings,
        ];
    }
}

function rootPath(string $value): string
{
    if (str_contains($value, "\0") || str_starts_with(str_replace('\\', '/', $value), '//')) {
        throw new InputError('Use a local project directory.');
    }
    $root = realpath($value);
    if ($root === false || !is_dir($root) || !is_readable($root)) {
        throw new InputError('Project root is missing or unreadable.');
    }
    return $root;
}

function relativePath(string $path): string
{
    $path = str_replace('\\', '/', $path);
    if ($path === '' || preg_match('~[\x00-\x1f:]|(^|/)(?:\.\.?)(?:/|$)|^/|//|/$~', $path)) {
        throw new InputError('File options must be relative paths inside the project.');
    }
    return $path;
}

function samePath(string $left, string $right): bool
{
    return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($left, $right) === 0 : $left === $right;
}

function localEntry(string $root, string $relative): ?string
{
    $current = $root;
    foreach (explode('/', $relative) as $part) {
        $expected = rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $part;
        if (is_link($expected)) {
            return null;
        }
        $resolved = realpath($expected);
        if ($resolved === false || !samePath($expected, $resolved)) {
            return null;
        }
        $current = $resolved;
    }
    return $current;
}

function listFiles(string $root, string $directory, callable $accept, Report $report, string $side): array
{
    $requested = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $directory);
    if (!file_exists($requested) && !is_link($requested)) {
        return [];
    }
    $dirs = [$directory];
    $files = [];
    while ($dirs !== []) {
        $relative = array_pop($dirs);
        $path = localEntry($root, $relative);
        if ($path === null || !is_dir($path) || !is_readable($path)) {
            $report->add('unknown', 'SOURCE_PATH_UNAVAILABLE', $relative, data: ['side' => $side]);
            continue;
        }
        try {
            foreach (new DirectoryIterator($path) as $entry) {
                if ($entry->isDot() || str_starts_with($entry->getFilename(), '.')) {
                    continue;
                }
                $name = $entry->getFilename();
                if (in_array($name, ['vendor', 'node_modules'], true)) {
                    continue;
                }
                $child = $relative . '/' . $name;
                if ($entry->isLink()) {
                    $report->add('unknown', 'SOURCE_PATH_UNAVAILABLE', $child, data: ['side' => $side]);
                } elseif ($entry->isDir()) {
                    $dirs[] = $child;
                } elseif ($entry->isFile() && $accept($child)) {
                    $files[] = $child;
                }
            }
        } catch (RuntimeException) {
            $report->add('unknown', 'SOURCE_PATH_UNAVAILABLE', $relative, data: ['side' => $side]);
        }
    }
    sort($files, SORT_STRING);
    return $files;
}

function source(string $root, string $relative, Report $report, string $side): ?string
{
    $path = localEntry($root, $relative);
    if ($path !== null && is_file($path) && is_readable($path)) {
        $contents = @file_get_contents($path, false, null, 0, MAX_FILE_BYTES + 1);
        if ($contents !== false && strlen($contents) <= MAX_FILE_BYTES && preg_match('//u', $contents) === 1) {
            return str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents;
        }
    }
    $report->add('unknown', 'SOURCE_PATH_UNAVAILABLE', $relative, data: ['side' => $side]);
    return null;
}

/** @return list<PhpToken> */
function phpTokens(string $text, bool $validate = true): array
{
    return array_values(array_filter(
        PhpToken::tokenize($text, $validate ? TOKEN_PARSE : 0),
        static fn (PhpToken $token): bool => !in_array(
            $token->id, [T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_INLINE_HTML, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true
        )
    ));
}

function tokenText(array $tokens, int $index): string
{
    return $tokens[$index]->text ?? '';
}

/** Return the matching token index, ignoring delimiters inside string tokens. */
function closing(array $tokens, int $open): ?int
{
    $pairs = ['(' => ')', '[' => ']', '{' => '}'];
    $first = tokenText($tokens, $open);
    if (!isset($pairs[$first])) {
        return null;
    }
    $stack = [$pairs[$first]];
    for ($index = $open + 1, $size = count($tokens); $index < $size; $index++) {
        $token = $tokens[$index];
        if ($token->id === T_CONSTANT_ENCAPSED_STRING || $token->id === T_ENCAPSED_AND_WHITESPACE) {
            continue;
        }
        $text = $token->text;
        if (isset($pairs[$text])) {
            $stack[] = $pairs[$text];
        } elseif ($text === '${' || $text === '#[') {
            $stack[] = $text === '#[' ? ']' : '}';
        } elseif (in_array($text, [')', ']', '}'], true)) {
            if (array_pop($stack) !== $text) {
                return null;
            }
            if ($stack === []) {
                return $index;
            }
        }
    }
    return null;
}

/** Split a delimited value into top-level comma-separated token lists. */
function arguments(array $tokens, int $open, int $close): array
{
    $out = [];
    $start = $open + 1;
    for ($index = $start; $index < $close; $index++) {
        $text = tokenText($tokens, $index);
        if (in_array($text, ['(', '[', '{'], true)) {
            $nested = closing($tokens, $index);
            if ($nested === null || $nested >= $close) {
                return [];
            }
            $index = $nested;
        } elseif ($text === ',') {
            $out[] = array_slice($tokens, $start, $index - $start);
            $start = $index + 1;
        }
    }
    if ($start < $close) {
        $out[] = array_slice($tokens, $start, $close - $start);
    }
    return $out;
}

function literal(array $tokens, bool $js = false): ?string
{
    if (count($tokens) !== 1 || $tokens[0]->id !== T_CONSTANT_ENCAPSED_STRING) {
        return null;
    }
    $raw = $tokens[0]->text;
    $quote = $raw[0];
    $inside = substr($raw, 1, -1);
    if (!$js && $quote === "'") {
        return preg_replace_callback('/\\\\([\\\\\x27])/', static fn (array $m): string => $m[1], $inside);
    }
    if (preg_match('/\\\\(?:u|x|[0-9])/', $inside)) {
        return null;
    }
    $escapes = ['n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'f' => "\f",
        '\\' => '\\', '"' => '"', "'" => "'", '$' => '$', '/' => '/'];
    if ($js && preg_match('/\\\\[^nrtvf\\\\\x22\x27\/]/', $inside)) {
        return null;
    }
    return preg_replace_callback('/\\\\(.)/s', static fn (array $m): string => $escapes[$m[1]] ?? $m[0], $inside);
}

function arrayBounds(array $tokens): ?array
{
    $open = 0;
    if (($tokens[0]->id ?? null) === T_ARRAY && tokenText($tokens, 1) === '(') {
        $open = 1;
    } elseif (tokenText($tokens, 0) !== '[') {
        return null;
    }
    $close = closing($tokens, $open);
    return $close === count($tokens) - 1 ? [$open, $close] : null;
}

function tagIdentifier(?string $value): ?string
{
    return $value !== null && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $value) ? strtolower($value) : null;
}
