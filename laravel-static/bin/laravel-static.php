<?php
declare(strict_types=1);

namespace SaaSPreflight\LaravelStatic;

require __DIR__ . '/../src/Support.php';
require __DIR__ . '/../src/MigrationSafety.php';
require __DIR__ . '/../src/TranslationGuard.php';

function usage(): string
{
    return <<<'TEXT'
Laravel Static · 0.1.0-alpha.1

  php bin/laravel-static.php migration-safety --old OLD --new NEW [--format text|json]
  php bin/laravel-static.php translation-guard --root ROOT --base en --locale tr
      --browser RELATIVE_JSON [--lang-dir RELATIVE_DIR] [--format text|json]

Exit: 0 supported checks clear, 1 findings, 2 input/usage error, 3 unknown only.
The tool reads source text locally without executing target files or contacting a database.
TEXT;
}

function options(array $args, array $required, array $optional): array
{
    $known = array_fill_keys([...$required, ...$optional, '--format'], true);
    $options = [];
    while ($args !== []) {
        $flag = array_shift($args);
        $value = array_shift($args);
        if (!isset($known[$flag]) || isset($options[$flag]) || $value === null || $value === ''
            || str_starts_with($value, '--')) {
            throw new InputError('Invalid, duplicate or missing option.');
        }
        $options[$flag] = $value;
    }
    foreach ($required as $flag) {
        if (!isset($options[$flag])) {
            throw new InputError('A required option is missing. Run --help.');
        }
    }
    $format = $options['--format'] ?? 'text';
    if (!in_array($format, ['text', 'json'], true)) {
        throw new InputError('Output format must be text or json.');
    }
    $options['--format'] = $format;
    return $options;
}

function main(array $argv): int
{
    $command = $argv[1] ?? '--help';
    if ($command === '--help' || $command === '-h') {
        echo usage(), PHP_EOL;
        return 0;
    }
    if ($command === '--version') {
        echo VERSION, PHP_EOL;
        return 0;
    }
    if (!extension_loaded('tokenizer')) {
        throw new InputError('The PHP tokenizer extension is required.');
    }
    $args = array_slice($argv, 2);
    $report = new Report($command);
    if ($command === 'migration-safety') {
        $config = options($args, ['--old', '--new'], []);
        migrationSafety(rootPath($config['--old']), rootPath($config['--new']), $report);
    } elseif ($command === 'translation-guard') {
        $config = options($args, ['--root', '--base', '--locale', '--browser'], ['--lang-dir']);
        translationGuard(
            rootPath($config['--root']), $config['--base'], $config['--locale'],
            $config['--browser'], $config['--lang-dir'] ?? null, $report
        );
    } else {
        throw new InputError('Unknown check. Run --help.');
    }

    $result = $report->result();
    if ($config['--format'] === 'json') {
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), PHP_EOL;
    } else {
        foreach ($result['findings'] as $finding) {
            printf("%s %s %s:%d\n", strtoupper($finding['severity']), $finding['code'], $finding['path'], $finding['line']);
            $data = array_diff_key($finding, array_flip(['severity', 'code', 'path', 'line']));
            if ($data !== []) {
                echo '  ', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), PHP_EOL;
            }
        }
        printf("%s: %s (%d error, %d unknown)\n", $command, $result['status'], $result['summary']['errors'], $result['summary']['unknown']);
    }
    return match ($result['status']) {
        'findings' => 1,
        'unknown' => 3,
        default => 0,
    };
}

try {
    exit(main($argv));
} catch (InputError $error) {
    fwrite(STDERR, 'Laravel Static: ' . $error->getMessage() . PHP_EOL);
    exit(2);
}
