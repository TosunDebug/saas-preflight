import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { spawnSync } from 'node:child_process';
import { previewChecks } from '../src/checks.js';
import { explainCompose } from '../src/compose.js';
function fixture(t) {
  const dir = mkdtempSync(join(tmpdir(), 'pipeline-preview-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  return (name, value) => { const file = join(dir, name); writeFileSync(file, value); return file; };
}
const workflow = "name: CI\non:\n  pull_request:\n    paths:\n      - 'src/**'\n      - '!src/generated/**'\njobs:\n  test:\n    name: unit\n    runs-on: ubuntu-latest\n    steps:\n      - run: echo ok\n";
test('checks report path skips and matching jobs with line evidence', t => {
  const f = fixture(t)('ci.yml',workflow);
  assert.equal(previewChecks(f,'pull_request',['docs/a.md'],['unit']).checks[0].status,'not_created');
  assert.equal(previewChecks(f,'pull_request',['src/generated/a.js'],['unit']).checks[0].status,'not_created');
  const hit = previewChecks(f,'pull_request',['src/a.js'],['CI / unit']).checks[0];
  assert.equal(hit.status,'possible'); assert.ok(hit.matches[0].line > 1);
  assert.equal(previewChecks(f,'merge_group',['src/a.js'],['unit']).checks[0].status,'not_created');
  assert.equal(previewChecks(f,'pull_request',[],['unit']).checks[0].status,'unknown');
});
test('job conditions, unknown filters, duplicate names and matrices remain unknown', t => {
  const f = fixture(t);
  const check = (y, name='unit') => previewChecks(f('w.yml',y),'pull_request',['src/a'],[name]).checks[0].status;
  assert.equal(check(workflow.replace('    runs-on:', '    if: always()\n    runs-on:')),'unknown');
  assert.equal(check(workflow.replace('    paths:', '    branches: [main]\n    paths:')),'unknown');
  assert.equal(check(workflow.replace('    runs-on:', '    strategy:\n      matrix:\n        node: [20, 22]\n    runs-on:')),'unknown');
  assert.equal(check(workflow + '  another:\n    name: unit\n    runs-on: ubuntu-latest\n'),'unknown');
  assert.equal(check(workflow,'missing'),'unknown');
  assert.equal(check(workflow.replace('    runs-on: ubuntu-latest\n    steps:\n      - run: echo ok','    uses: owner/repo/.github/workflows/shared.yml@main')),'unknown');
});
test('merge_group with unsupported path filtering remains unknown', t => {
  const f=fixture(t)('ci.yml',workflow.replace('pull_request:', 'merge_group:'));
  assert.equal(previewChecks(f,'merge_group',['src/a.js'],['unit']).checks[0].status,'unknown');
});
test('literal hash paths match and exclusion-only filters remain unknown', t => {
  const f=fixture(t);
  const check=(pattern,changed)=>previewChecks(f('w.yml',workflow.replace("      - 'src/**'\n      - '!src/generated/**'", "      - '"+pattern+"'")),'pull_request',[changed],['unit']).checks[0].status;
  assert.equal(check('#test','#test'),'possible');
  assert.equal(check('!src/generated/**','src/a.js'),'unknown');
});
test('compose shows source names and service distinction without values', t => {
  const f = fixture(t), secret='VALUE_MUST_NEVER_APPEAR';
  const c=f('compose.yml','services:\n  web:\n    image: "demo:${IMAGE:-' + secret + '}"\n    environment:\n      REGION: "${REGION}"\n    env_file:\n      - runtime.env\n  worker:\n    image: "$IMAGE"\n');
  const e1=f('one.env','IMAGE='+secret+'\nREGION='+secret+'\n');
  const e2=f('two.env','IMAGE=other-'+secret+'\n');
  const r=explainCompose(c,[e1,e2],['REGION']);
  const image=r.variables.find(x=>x.name==='IMAGE'), region=r.variables.find(x=>x.name==='REGION');
  assert.equal(image.source,'env_file_2'); assert.equal(image.valueDependent,true);
  assert.equal(region.source,'shell');
  assert.equal(region.runtime.find(x=>x.service==='web').environmentDeclared,true);
  assert.equal(region.runtime.find(x=>x.service==='web').serviceEnvFilePresent,true);
  assert.doesNotMatch(JSON.stringify(r), /VALUE_MUST_NEVER_APPEAR|other-VALUE/);
});
test('escaped dollars and unsupported nested expressions do not invent a result', t => {
  const f=fixture(t), c=f('c.yml','services:\n  app:\n    image: "$$LITERAL"\n    command: "${OUTER:-${INNER}}"\n');
  const r=explainCompose(c,[],[]);
  assert.equal(r.variables.some(x=>x.name==='LITERAL'),false);
  assert.ok(r.variables.some(x=>x.status==='unknown'));
});
test('a fallback with another variable is reported as unknown without values', t => {
  const f=fixture(t), c=f('c.yml','services:\n  app:\n    image: "${TAG:-$FALLBACK}"\n');
  const r=explainCompose(c,[],['FALLBACK']);
  assert.ok(r.variables.some(x=>x.name==='TAG'));
  assert.ok(r.variables.some(x=>x.status==='unknown' && x.reason==='unsupported interpolation expression'));
  assert.doesNotMatch(JSON.stringify(r),/sensitive-value/);
});
test('YAML aliases and duplicate keys are rejected without printing source text', t => {
  const f=fixture(t);
  assert.throws(()=>explainCompose(f('alias.yml','base: &a x\nservices:\n  web:\n    image: *a\n'),[],[]));
  assert.throws(()=>explainCompose(f('duplicate.yml','services: {}\nservices: {}\n'),[],[]));
});
test('CLI output is value-free and invalid YAML never includes input', t => {
  const f=fixture(t), marker='VALUE_MUST_NEVER_APPEAR';
  const c=f('c.yml','services:\n  app:\n    image: "${TOKEN:-'+marker+'}"\n');
  const e=f('e.env','TOKEN='+marker+'\n'), n=f('names.json','[]');
  const run=spawnSync(process.execPath,[resolve('bin/compose-env-sources.js'),c,'--env-file',e,'--shell-names',n],{encoding:'utf8'});
  assert.equal(run.status,0);assert.doesNotMatch(run.stdout+run.stderr,/VALUE_MUST_NEVER_APPEAR/);
  const broken=f('broken.yml','bad: ['+marker+'\n');
  const invalid=spawnSync(process.execPath,[resolve('bin/compose-env-sources.js'),broken],{encoding:'utf8'});
  assert.equal(invalid.status,2);assert.doesNotMatch(invalid.stdout+invalid.stderr,/VALUE_MUST_NEVER_APPEAR/);
});
test('irrelevant platform environment names do not break the default shell scan', t => {
  const f=fixture(t), c=f('c.yml','services:\n  app:\n    image: "${TOKEN}"\n');
  const run=spawnSync(process.execPath,[resolve('bin/compose-env-sources.js'),c],{encoding:'utf8',env:{...process.env,'BAD-NAME':'DO_NOT_PRINT','TOKEN':'DO_NOT_PRINT'}});
  assert.equal(run.status,0,run.stderr);
  assert.equal(JSON.parse(run.stdout).variables[0].source,'shell');
  assert.doesNotMatch(run.stdout+run.stderr,/DO_NOT_PRINT/);
});
