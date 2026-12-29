#!/usr/bin/env node
import { explainCompose } from '../src/compose.js';
import { readText } from '../src/read.js';
const help = 'Usage: compose-env-sources COMPOSE [--env-file FILE]... [--shell-names names.json]\nOnly variable names and source labels are printed, never values.\n';
try {
  const args = process.argv.slice(2);
  if (args.length === 1 && ['--help', '-h'].includes(args[0])) { process.stdout.write(help); process.exit(0); }
  const file = args.shift(), files = [];
  let shell = Object.keys(process.env).filter(name => /^[A-Za-z_][A-Za-z0-9_]*$/.test(name)), namesProvided = false;
  while (args.length) {
    const flag = args.shift(), value = args.shift();
    if (!value || value.startsWith('--')) throw Error('invalid args');
    if (flag === '--env-file') files.push(value);
    else if (flag === '--shell-names' && !namesProvided) { shell = JSON.parse(readText(value)); namesProvided = true; }
    else throw Error('invalid args');
  }
  if (!file || file.startsWith('--')) throw Error('invalid args');
  process.stdout.write(JSON.stringify(explainCompose(file, files, shell), null, 2) + '\n');
} catch { process.stderr.write('Invalid or unsupported input. No explanation was produced.\n' + help); process.exitCode = 2; }
