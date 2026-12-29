#!/usr/bin/env node
import { previewChecks } from '../src/checks.js';
import { readText } from '../src/read.js';
const help = 'Usage: checks-preview WORKFLOW --event pull_request|merge_group --changed paths.json --required checks.json\nInputs are local JSON string arrays. The preview does not query GitHub.\n';
try {
  const args = process.argv.slice(2);
  if (args.length === 1 && ['--help', '-h'].includes(args[0])) { process.stdout.write(help); process.exit(0); }
  if (args.length !== 7 || args[1] !== '--event' || args[3] !== '--changed' || args[5] !== '--required') throw Error('args');
  const result = previewChecks(args[0], args[2], JSON.parse(readText(args[4])), JSON.parse(readText(args[6])));
  process.stdout.write(JSON.stringify(result, null, 2) + '\n');
} catch { process.stderr.write('Invalid or unsupported input. No preview was produced.\n' + help); process.exitCode = 2; }
