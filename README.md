# SaaS Preflight

[Türkçe](README.tr.md) · [v0.1.0-alpha.1](https://github.com/TosunDebug/saas-preflight/releases/tag/v0.1.0-alpha.1) · [MIT](LICENSE)

Will a Laravel change break an older worker? Did the npm package lose files between releases? Choose a check below. Each directory works independently.

## Try it locally

Unpack the source archive or clone this repository. Run the synthetic example from the root with Python 3.10+. The second command requires PHP 8.2+ and tokenizer.

```sh
python hooks/hook_check.py hooks/example.json --sample hooks/sample.json
php laravel-static/tests/run.php
```

The first command returns `pass` with no issues. Add `"success_only": true` to the example contract. Expect `mismatch` because Codex can fire the hook after a nonzero Bash exit.

| Check | Question addressed |
| --- | --- |
| [Migration safety](laravel-static/README.md) | Match dropped or renamed columns to old query references. |
| [Translation guard](laravel-static/README.md) | Compare Laravel keys, browser JSON and placeholders. |
| [Tenant pair](laravel-runtime/README.md) | Run two explicit tenant jobs and compare observations on one worker. |
| [Queue pulse](laravel-runtime/README.md) | Distinguish a late scheduler tick from an unprocessed queue probe. |
| [Schedule preview](laravel-runtime/README.md) | Check time pairs and missing or repeated local times across DST changes. |
| [Tab save](filament/README.md) | Validate and save one form while other drafts remain incomplete. |
| [Row window](filament/README.md) | Keep at most three pages in a read-only Livewire table. |
| [Archive diff](package-release/README.md) | Flag lost npm entry points and missing protected files. |
| [Platform diff](package-release/README.md) | Compare platform-specific dependencies between npm v3 lockfiles. |
| [Checks preview](pipeline/README.md) | Inspect a supplied diff against workflow filters and required checks. |
| [Compose env sources](pipeline/README.md) | Trace environment variable sources without printing values. |
| [Hook contract](hooks/README.md) | Check field assumptions against Codex and Claude Code event profiles. |

## Local tests

Run each command in its directory. Use synthetic inputs for the CLI and integration tests.

- `hooks` · `python -m unittest discover -s tests`
- `laravel-static` · `php tests/run.php`
- `pipeline`, `package-release` · Node.js 22+ · `npm ci --ignore-scripts` → `npm test`
- `laravel-runtime`, `filament` · PHP 8.4 + SQLite · `composer install --no-plugins --no-scripts` → `composer test`

This alpha is distributed as source. Read the module guides before integrating into an app. Queue experiments can create jobs and database records. Use an isolated test environment. Static checks cover a limited subset. Investigate unknown results manually.

## Paid companion

[Release Compare](https://tools.webboss.com.tr/tools/release-compare) is a separate paid product. Find what differs between local, staging and production before a Laravel release: missing .env keys, debug mode, queues, migrations and schedules. Sales are not open yet. This repository stays free under the MIT license.
