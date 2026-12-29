import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createGzip } from 'node:zlib';
import { createWriteStream } from 'node:fs';
import { pipeline } from 'node:stream/promises';
import { spawnSync } from 'node:child_process';
import tar from 'tar-stream';
import { compareArchives, compareLocks } from '../src/index.js';

async function fixture() { return mkdtemp(join(tmpdir(),'package-guard-')); }
async function archive(root,name,manifest,extra) {
  const path=join(root,name+'.tgz'), pack=tar.pack();
  const done=pipeline(pack,createGzip(),createWriteStream(path));
  pack.entry({name:'package/package.json'},JSON.stringify(manifest));
  for(const [name,content] of Object.entries(extra)) pack.entry({name:'package/'+name},content);
  pack.finalize(); await done; return path;
}
test('losing an entry declaration requires fallback review', async () => {
  const dir=await fixture();
  const next=await archive(dir,'next',{name:'sample'},{});
  for (const key of ['main','module','types','typings']) {
    const old=await archive(dir,key,{name:'sample',[key]:'dist/index.js'},{'dist/index.js':'ok'});
    const report=await compareArchives(old,next);
    assert.equal(report.status,'unknown');
    assert.ok(report.findings.some(f=>f.location===key));
  }
});

const manifest={name:'example',version:'1.0.0',exports:{'.':'./dist/index.js'},bin:{example:'bin/run.js'}};
test('archive compares declared targets and protected CSS/chunks without executing contents', async () => {
  const dir=await fixture(), old=await archive(dir,'old',manifest,{'dist/index.js':'old','dist/chunk.js':'a','styles/x.css':'a','bin/run.js':'x'});
  const ok=await archive(dir,'ok',manifest,{'dist/index.js':'new','dist/chunk.js':'changed','styles/x.css':'changed','bin/run.js':'x'});
  const bad=await archive(dir,'bad',manifest,{'dist/index.js':'new','styles/x.css':'changed'});
  assert.equal((await compareArchives(old,ok,['dist/*.js','styles/*.css'])).status,'pass');
  const report=await compareArchives(old,bad,['dist/*.js','styles/*.css']);
  assert.equal(report.status,'fail');
  assert.ok(report.findings.some(f=>f.code==='MISSING_DECLARED_TARGET' && f.path==='bin/run.js'));
  assert.ok(report.findings.some(f=>f.code==='PROTECTED_FILE_REMOVED' && f.path==='dist/chunk.js'));
  assert.equal((await compareArchives(old,ok,['missing/*.css'])).status,'unknown');
});
test('array fallbacks and unmatched wildcard exports are unknown', async () => {
  const dir=await fixture(), old=await archive(dir,'old',manifest,{'dist/index.js':'x','bin/run.js':'x'});
  const candidate=await archive(dir,'new',{...manifest,exports:{'.':['./dist/index.js','./dist/fallback.js'],'./*':'./src/*.js'}},{'dist/index.js':'x','bin/run.js':'x'});
  const report=await compareArchives(old,candidate);
  assert.equal(report.status,'unknown');
  assert.ok(report.findings.some(f=>f.code==='FALLBACK_TARGETS'));
  assert.ok(report.findings.some(f=>f.code==='UNRESOLVED_WILDCARD'));
});
test('removed named bin and export entries are reported', async () => {
  const dir=await fixture(), previous={...manifest,exports:{'.':'./dist/index.js','./extra':'./dist/extra.js'}};
  const old=await archive(dir,'old',previous,{'dist/index.js':'x','dist/extra.js':'x','bin/run.js':'x'});
  const candidate=await archive(dir,'new',{...manifest,bin:{},exports:{'.':'./dist/index.js'}},{'dist/index.js':'x','dist/extra.js':'x','bin/run.js':'x'});
  const report=await compareArchives(old,candidate);
  assert.equal(report.status,'fail');
  assert.ok(report.findings.some(f=>f.code==='BIN_ENTRY_REMOVED'));
  assert.ok(report.findings.some(f=>f.code==='EXPORT_ENTRY_REMOVED'));
});
test('an export explicitly set to null is a removed entry', async () => {
  const dir=await fixture(), previous={...manifest,exports:{'.':'./dist/index.js','./extra':'./dist/extra.js'}};
  const old=await archive(dir,'old',previous,{'dist/index.js':'x','dist/extra.js':'x','bin/run.js':'x'});
  const candidate=await archive(dir,'new',{...previous,exports:{'.':'./dist/index.js','./extra':null}},{'dist/index.js':'x','dist/extra.js':'x','bin/run.js':'x'});
  assert.equal((await compareArchives(old,old)).status,'pass');
  const report=await compareArchives(old,candidate);
  assert.equal(report.status,'fail');
  assert.ok(report.findings.some(f=>f.code==='EXPORT_ENTRY_REMOVED' && f.name==='./extra'));
});
test('a changed conditional export cannot silently pass', async () => {
  const dir=await fixture(), previous={...manifest,exports:{'.':{node:'./dist/index.js',default:'./dist/index.js'}}};
  const old=await archive(dir,'old',previous,{'dist/index.js':'x','bin/run.js':'x'});
  const candidate=await archive(dir,'new',{...previous,exports:{'.':{node:null,default:'./dist/index.js'}}},{'dist/index.js':'x','bin/run.js':'x'});
  const result=await compareArchives(old,candidate);
  assert.equal(result.status,'unknown');
  assert.ok(result.findings.some(f=>f.code==='DECLARED_TARGET_LOCATION_CHANGED'));
});
function lock(withMac=true,ownerVersion='1') {
  return {lockfileVersion:3,packages:{'':{dependencies:{runner:'1'}},'node_modules/runner':{version:ownerVersion,optionalDependencies:{'@runner/darwin-arm64':'1','@runner/linux-x64':'1'}},
    ...(withMac?{'node_modules/@runner/darwin-arm64':{version:'1',os:['darwin'],cpu:['arm64'],optional:true}}:{}),
    'node_modules/@runner/linux-x64':{version:'1',os:['linux'],cpu:['x64'],optional:true}}};
}
async function json(root,name,data) { const p=join(root,name+'.json');await writeFile(p,JSON.stringify(data));return p; }
test('lockfile loss reports only matching prior platform with unchanged owning package', async () => {
  const dir=await fixture(), old=await json(dir,'old',lock()), missing=await json(dir,'missing',lock(false));
  assert.equal((await compareLocks(old,missing,[{os:'linux',cpu:'x64'}])).status,'pass');
  const lost=await compareLocks(old,missing,[{os:'darwin',cpu:'arm64'}]);
  assert.equal(lost.status,'fail'); assert.equal(lost.findings[0].code,'PLATFORM_RECORD_MISSING');
  const changed=await json(dir,'changed',lock(false,'2'));
  assert.equal((await compareLocks(old,changed,[{os:'darwin',cpu:'arm64'}])).status,'unknown');
  const removed=lock(false);delete removed.packages['node_modules/runner']; delete removed.packages[''].dependencies.runner;
  assert.equal((await compareLocks(old,await json(dir,'removed',removed),[{os:'darwin',cpu:'arm64'}])).status,'unknown');
});
test('missing baseline metadata and absent libc are unknown', async () => {
  const dir=await fixture(), oldData=lock(); delete oldData.packages['node_modules/@runner/linux-x64'].cpu;
  const old=await json(dir,'old',oldData), same=await json(dir,'same',oldData);
  assert.equal((await compareLocks(old,same,[{os:'linux',cpu:'x64'}])).status,'unknown');
  oldData.packages['node_modules/@runner/linux-x64'].cpu=['x64'];
  oldData.packages['node_modules/@runner/linux-x64'].libc=['musl'];
  const linux=await json(dir,'linux',oldData);
  assert.equal((await compareLocks(linux,linux,[{os:'linux',cpu:'x64'}])).status,'unknown');
});
test('candidate platform metadata must still allow the target', async () => {
  const dir=await fixture(), previous=lock();
  previous.packages['node_modules/@runner/linux-x64'].libc=['glibc'];
  const base=await json(dir,'base',previous);
  assert.equal((await compareLocks(base,base,[{os:'linux',cpu:'x64',libc:'glibc'}])).status,'pass');
  for (const [field,value] of [['os',['win32']],['cpu',['arm64']],['libc',['musl']],['os',undefined],['cpu',undefined],['libc',undefined]]) {
    const candidate=structuredClone(previous);
    if (value === undefined) delete candidate.packages['node_modules/@runner/linux-x64'][field];
    else candidate.packages['node_modules/@runner/linux-x64'][field]=value;
    const report=await compareLocks(base,await json(dir,'candidate',candidate),[{os:'linux',cpu:'x64',libc:'glibc'}]);
    assert.equal(report.status,'unknown',field);
    assert.ok(report.findings.some(f=>f.code==='CANDIDATE_PLATFORM_METADATA_UNCERTAIN'),field);
  }
});
test('CLI fails closed for invalid input and exposes version', () => {
  const run=(...args)=>spawnSync(process.execPath,['bin/cli.js',...args],{encoding:'utf8'});
  assert.equal(run('--version').stdout.trim(),'0.1.0-alpha.1');
  assert.equal(run('lock','--base','missing','--candidate','missing','--target','linux,x64').status,2);
  assert.equal(run('archive','--base','missing').status,2);
});
