# Pipeline Preflight

Offline previews for two specific questions. The package is an early alpha and does not contact GitHub or Docker.

## Install and try

Requires Node.js 22 or newer. From this package directory:

```sh
npm ci
npm test
node bin/checks-preview.js examples/workflow.yml --event pull_request --changed examples/paths.json --required examples/checks.json
node bin/compose-env-sources.js examples/compose.yml --env-file examples/compose.env --shell-names examples/shell-names.json
```

The first command previews a docs-only change against a synthetic workflow that runs only for `src/**`. Its `unit` check has status `not_created`. The second command shows names and source labels for `IMAGE_TAG` and `REGION`. Example files contain only fixture values.

For a local installation, run `npm install --save-dev /path/to/pipeline` in an existing project and invoke the installed `checks-preview` and `compose-env-sources` binaries. No registry publication is implied.

## Required checks preview

```sh
checks-preview workflow.yml --event pull_request --changed changed-paths.json --required required-checks.json
```

Both JSON files are arrays of strings. Changed paths are repository-relative. Required names are supplied by you. A result of `possible` means one static job could report a matching check, not that it ran, passed, or is required in GitHub. `not_created` means the selected workflow does not run for the supplied event or path list. `unknown` requires inspection. Job conditions, matrices, branch/type filters, unsupported glob syntax, duplicate names and an empty changed-path list remain unknown. The tool neither fetches branch protection nor verifies whether the supplied diff is complete. A different workflow may publish the same check.

Supported events are `pull_request` and `merge_group`. Path patterns support literals, `*`, `**` and ordered `!` exclusions in `paths`. An exclusion-only list and unsupported glob forms are unknown. Locations refer to the selected workflow YAML. This is a local preview, not GitHub's full event or expression evaluator.

## Compose interpolation sources

```sh
compose-env-sources compose.yml --env-file first.env --env-file second.env
```

Only variable names, source labels and YAML line numbers are reported. Values are never printed. Later explicitly supplied files take precedence over earlier files, and names present in the invoking process environment take precedence over the files. Pass `--shell-names names.json` to use an explicit JSON string array instead of the current process's environment names. Automatic `.env` discovery is not performed. `not_seen` means only that the name was absent from the supplied sources, not that Compose will lack a value.

The report separately shows whether each service explicitly declares a runtime environment variable and whether an `env_file` entry is present. It does not read the service's `env_file` or image defaults. `valueDependent: true` means the outcome of a colon operator depends on whether a value is empty. Includes, extends, nested expressions, merge overrides and unsupported dotenv syntax are incomplete or unknown. The result does not calculate resolved values and cannot prove what a container receives. Inspect outputs before sharing, since variable and service names can themselves be sensitive.

Both CLIs require local files. They do not execute workflow steps, invoke Compose, modify inputs or evaluate arbitrary code.

[Türkçe](README.tr.md) · [GitHub required checks](https://docs.github.com/en/pull-requests/collaborating-with-pull-requests/collaborating-on-repositories-with-code-quality-features/troubleshooting-required-status-checks) · [Compose interpolation](https://docs.docker.com/compose/how-tos/environment-variables/variable-interpolation/)
