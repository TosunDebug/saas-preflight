#!/usr/bin/env node
import { compareArchives, compareLocks } from '../src/index.js';

const usage = 'package-release-guard archive --base old.tgz --candidate new.tgz [--protect glob]...\npackage-release-guard lock --base old-lock.json --candidate new-lock.json --target os,cpu[,libc]...';
async function main(argv) {
  if (argv.length === 1 && ['--help','-h'].includes(argv[0])) { console.log(usage); return 0; }
  if (argv.length === 1 && argv[0] === '--version') { console.log('0.1.0-alpha.1'); return 0; }
  const mode=argv.shift(), values={base:null,candidate:null,protect:[],target:[]};
  while (argv.length) {
    const key=argv.shift(), value=argv.shift();
    if (!value || !['--base','--candidate','--protect','--target'].includes(key)) throw new Error('USAGE');
    const name=key.slice(2);
    if (['base','candidate'].includes(name)) { if (values[name] !== null) throw new Error('USAGE'); values[name]=value; }
    else values[name].push(value);
  }
  if (!values.base || !values.candidate) throw new Error('USAGE');
  let report;
  if (mode==='archive' && !values.target.length) report=await compareArchives(values.base,values.candidate,values.protect);
  else if (mode==='lock' && !values.protect.length && values.target.length) {
    const targets=values.target.map(t=>{const parts=t.split(',');if(parts.length<2 || parts.length>3 || parts.some(x=>!x)) throw new Error('USAGE');return {os:parts[0],cpu:parts[1],...(parts[2]?{libc:parts[2]}:{})};});
    report=await compareLocks(values.base,values.candidate,targets);
  } else throw new Error('USAGE');
  console.log(JSON.stringify(report,null,2));
  return report.status==='pass'?0:report.status==='fail'?1:2;
}
try { process.exitCode=await main(process.argv.slice(2)); }
catch (error) { console.error('package-release-guard: '+ (error?.code?.startsWith('E') ? 'INPUT_IO' : error.message)); process.exitCode=2; }
