<?php
declare(strict_types=1);

const FIXTURE = __DIR__ . '/../fixtures';
const COMMAND = __DIR__ . '/../bin/laravel-static.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function command(array $arguments): array
{
    $process = proc_open(
        [PHP_BINARY, COMMAND, ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    expect(is_resource($process), 'CLI process unavailable');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

function report(array $arguments, int $exit): array
{
    [$code, $output, $error] = command([...$arguments, '--format', 'json']);
    expect($code === $exit, "Expected exit $exit, got $code: $error $output");
    expect($error === '', 'A valid report must keep stderr empty');
    expect(!str_contains($output, PROJECT_ROOT), 'Report leaked its absolute fixture root');
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

function only(array $report, string $code): array
{
    return array_values(array_filter($report['findings'], fn ($f) => $f['code'] === $code));
}

function migration(string $new): array
{
    return ['migration-safety', '--old', FIXTURE . '/migration/old', '--new', FIXTURE . '/migration/' . $new];
}

function translation(string $subdir): array
{
    return [
        'translation-guard', '--root', FIXTURE . '/' . $subdir,
        '--base', 'en', '--locale', 'tr', '--browser', 'resources/translations.json',
    ];
}

define('PROJECT_ROOT', realpath(FIXTURE));
$tests = [
    'migration matches literal old evidence across where and select' => function (): void {
        $got = report(migration('new'), 1);
        $matches = only($got, 'MIGRATION_BREAKS_OLD_REFERENCE');
        expect(count($matches) === 2, 'Expected exactly two used columns');
        $cols = array_column($matches, 'column');
        sort($cols);
        expect($cols === ['display_name', 'nickname'], 'Matched wrong columns or a rollback');
        foreach ($matches as $match) {
            expect($match['table'] === 'members', 'Wrong table');
            expect($match['references'][0]['path'] === 'app/ReadMembers.php', 'Missing old use location');
            expect($match['references'][0]['line'] === 3, 'Wrong old use line');
        }
        $referencesByColumn = array_column($matches, 'references', 'column');
        expect(array_column($referencesByColumn['nickname'], 'line') === [3, 7], 'Direct SQL pluck operand was not detected');
        expect(array_column($referencesByColumn['display_name'], 'line') === [3, 8], 'Terminal get operand was not detected');
        $unmatched = only($got, 'MIGRATION_UNMATCHED_OPERATION');
        expect(count($unmatched) === 1 && $unmatched[0]['column'] === 'old_status', 'Ignored table qualification');
        expect(count(only($got, 'MIGRATION_UNRESOLVED_OPERATION')) === 1, 'Dynamic schema operation did not stay uncertain');
        expect(!str_contains(json_encode($got), 'untouched'), 'Rollback leaked into forward analysis');
    },
    'migration allows additive change and ignores historical migration' => function (): void {
        $got = report(migration('clean'), 0);
        expect($got['status'] === 'pass' && $got['findings'] === [], 'Unexpected additive finding');
    },
    'migration changes to an already known file remain unknown' => function (): void {
        $got = report(migration('historical-edit'), 3);
        expect($got['status'] === 'unknown', 'Existing migration edit was treated as definitive');
        expect(count(only($got, 'MIGRATION_HISTORY_CHANGED')) === 1, 'Changed history was not reported');
    },
    'translation checks all three surfaces' => function (): void {
        $got = report(translation('translation'), 1);
        expect(count(only($got, 'TRANSLATION_MISSING_SOURCE')) === 1, 'Wrong missing source count');
        expect(count(only($got, 'TRANSLATION_MISSING_LOCALE')) === 1, 'Wrong locale miss count');
        expect(count(only($got, 'TRANSLATION_MISSING_BROWSER')) >= 2, 'Missing browser export absent');
        expect(count(only($got, 'TRANSLATION_PLACEHOLDER_DRIFT')) >= 2, 'Missing locale or browser drift');
        $replacement = only($got, 'TRANSLATION_CALL_MISSING_REPLACEMENT');
        expect(array_column($replacement, 'missing', 'path') === [
            'app/Page.php' => ['person'], 'resources/js/example.js' => ['code'],
        ], 'Wrong replacement findings');
        expect(count(only($got, 'TRANSLATION_DYNAMIC_CALL')) === 1, 'Dynamic JS call not identified');
        expect(count(only($got, 'TRANSLATION_DYNAMIC_CATALOGUE')) === 1, 'Dynamic PHP catalogue not identified');
        expect(count(only($got, 'TRANSLATION_NAMESPACED_KEY')) === 1, 'Vendor key should stay uncertain');
        $raw = json_encode($got);
        expect(!str_contains($raw, 'fake_') && !str_contains($raw, 'Synthetic server text'), 'Ignored text appeared in report');
    },
    'translation accepts valid Laravel variants including camelCase' => function (): void {
        $got = report(translation('translation-clean'), 0);
        expect($got['findings'] === [], 'False finding in clean fixture');
    },
    'Laravel replacements preserve the actual caller key case' => function (): void {
        $got = report(translation('translation-caller-case'), 1);
        $missing = only($got, 'TRANSLATION_CALL_MISSING_REPLACEMENT');
        expect(array_column($missing, 'missing', 'key') === [
            'messages.welcome' => ['name'], 'messages.profile' => ['firstName'],
        ], 'Wrongly cased Laravel caller key was accepted');
        $drift = only($got, 'TRANSLATION_PLACEHOLDER_DRIFT');
        expect(count($drift) === 1 && $drift[0]['expected'] === ['firstName'] && $drift[0]['actual'] === ['firstname'],
            'Wrongly cased locale placeholder was accepted');
    },
    'invalid input returns a controlled error' => function (): void {
        [$code, $stdout, $stderr] = command([
            'translation-guard', '--root', FIXTURE . '/translation-clean',
            '--base', 'en', '--locale', 'tr', '--browser', '../outside.json',
        ]);
        expect($code === 2 && $stdout === '', 'Unsafe relative path should be rejected');
        expect(!str_contains($stderr, 'outside.json'), 'Invalid path was reflected');
    },
    'version command succeeds' => function (): void {
        [$code, $stdout, $stderr] = command(['--version']);
        expect($code === 0 && trim($stdout) === '0.1.0-alpha.1' && $stderr === '', 'Wrong alpha version');
    },
];

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        $failures++;
        fwrite(STDERR, "FAIL $name: {$error->getMessage()}\n");
    }
}
echo count($tests) . " checks, $failures failures\n";
exit($failures > 0 ? 1 : 0);
