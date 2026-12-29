# Package Release Guard

Compare two local npm tarballs or npm v3 lockfiles before release. The tool reads archive entries without extracting them or running package scripts. It is an alpha with a deliberately limited scope.

## Usage

```sh
npm ci --ignore-scripts
node bin/cli.js archive --base previous.tgz --candidate candidate.tgz --protect 'dist/**/*.js' --protect 'styles/**/*.css'
node bin/cli.js lock --base previous-lock.json --candidate candidate-lock.json --target darwin,arm64 --target linux,x64,glibc
```

The included synthetic example demonstrates a missing platform record and exits 1:

```sh
node bin/cli.js lock --base examples/previous-lock.json --candidate examples/candidate-lock.json --target darwin,arm64
```

The archive comparison checks declared exports, bin, main, module, types and typings targets and reports removed named exports and commands. A protected glob compares matching baseline filenames with the candidate. New file contents may differ. A baseline glob with no matches is unknown. Wildcard exports, read errors, unsupported layouts, export fallback arrays and symbolic links cannot be treated as proof of completeness.

The lock comparison follows optional dependencies from the previous npm lockfile v3 and requires explicit prior OS and CPU metadata. It reports a missing platform record only when its owning package version and optional declaration remain present. Missing or incompatible candidate OS, CPU or relevant libc metadata is unknown. Removed owners, changed versions, absent metadata and absent target libc are not proof of a regression. A pass is limited to records actually checked.

Both commands output JSON. Exit 0 means no findings in the supported comparison, 1 means an identified missing entry, and 2 means unknown or invalid input. Findings can contain supplied file names and package names. Inspect reports before sharing.

## Limits

The archive is capped at 64 MiB uncompressed, 10,000 entries and a 1 MiB package manifest. The lockfile cap is 16 MiB. Non-file archive entries, exports fallbacks and unrecognized package metadata are marked unknown. This tool does not prove npm installability, execute entrypoints, validate JavaScript, infer platform metadata, or attest to archive authenticity. Separate clean installations and platform CI remain necessary.

The ideas build on [npm package lock documentation](https://docs.npmjs.com/cli/v11/configuring-npm/package-lock-json), [npm manifest documentation](https://docs.npmjs.com/cli/v11/configuring-npm/package-json), and reported [missing npm platform records](https://github.com/npm/cli/issues/10043). [Publint](https://publint.dev/docs/cli) provides complementary package validation.
