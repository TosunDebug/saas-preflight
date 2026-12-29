import { createReadStream } from 'node:fs';
import { createGunzip } from 'node:zlib';
import { Transform } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { posix } from 'node:path';
import tar from 'tar-stream';
import { minimatch } from 'minimatch';

const MAX_ARCHIVE = 64 * 1024 * 1024, MAX_ENTRIES = 10000, MAX_MANIFEST = 1024 * 1024;
export async function inspectArchive(file) {
  const files = new Set(), unknown = [], extract = tar.extract();
  let expanded = 0, count = 0, manifest;
  const bounded = new Transform({ transform(chunk, _encoding, callback) {
    expanded += chunk.length;
    callback(expanded > MAX_ARCHIVE ? new Error('ARCHIVE_LIMIT') : null, chunk);
  } });
  extract.on('entry', (header, entry, next) => {
    try {
      if (++count > MAX_ENTRIES) throw new Error('ENTRY_LIMIT');
      const name = header.name;
      if (typeof name !== 'string' || name.includes('\\') || name.startsWith('/') ||
          name.split('/').includes('..') || !name.startsWith('package/') ||
          posix.normalize(name).replace(/\/$/, '') !== name.replace(/\/$/, '')) throw new Error('INVALID_ARCHIVE_PATH');
      const local = name.slice(8).replace(/\/$/, '');
      if (header.type === 'directory') { entry.resume(); entry.on('end', next); return; }
      if (!['file','contiguous-file'].includes(header.type)) {
        unknown.push({code:'UNSUPPORTED_ENTRY',path:local});
        entry.resume(); entry.on('end', next); return;
      }
      if (files.has(local)) throw new Error('DUPLICATE_PATH');
      files.add(local);
      const chunks = []; let size = 0;
      entry.on('data', chunk => {
        if (local !== 'package.json') return;
        size += chunk.length;
        if (size > MAX_MANIFEST) { extract.destroy(new Error('MANIFEST_LIMIT')); return; }
        chunks.push(chunk);
      });
      entry.on('end', () => {
        if (local === 'package.json') {
          try { manifest = JSON.parse(Buffer.concat(chunks).toString('utf8')); }
          catch { extract.destroy(new Error('INVALID_MANIFEST')); return; }
        }
        next();
      });
      entry.on('error', error => extract.destroy(error));
    } catch(error) { entry.resume(); extract.destroy(error); }
  });
  await pipeline(createReadStream(file), createGunzip(), bounded, extract);
  if (!manifest || typeof manifest !== 'object' || Array.isArray(manifest)) throw new Error('MISSING_MANIFEST');
  return {files, manifest, unknown};
}

function targets(manifest) {
  const found = [], unknown = [];
  function visit(value, location) {
    if (typeof value === 'string') {
      if (!value.startsWith('./') || value.includes('\\') || value.split('/').includes('..')) {
        unknown.push({code:'UNSUPPORTED_TARGET',location}); return;
      }
      found.push({path:value.slice(2),location});
    } else if (value === null) return;
    else if (Array.isArray(value)) unknown.push({code:'FALLBACK_TARGETS',location});
    else if (value && typeof value === 'object') for (const [k,v] of Object.entries(value)) visit(v, location + '.' + k);
    else unknown.push({code:'UNSUPPORTED_TARGET',location});
  }
  if ('exports' in manifest) visit(manifest.exports,'exports');
  for (const field of ['main','module','types','typings']) {
    if (field in manifest) {
      const value=manifest[field];
      visit(typeof value === 'string' && !value.startsWith('./') ? './'+value : value,field);
    }
  }
  if ('bin' in manifest) {
    if (typeof manifest.bin === 'string') visit(manifest.bin.startsWith('./') ? manifest.bin : './'+manifest.bin,'bin');
    else if (manifest.bin && typeof manifest.bin === 'object' && !Array.isArray(manifest.bin)) {
      for (const [k,v] of Object.entries(manifest.bin)) visit(typeof v === 'string' && !v.startsWith('./') ? './'+v : v,'bin.'+k);
    } else unknown.push({code:'UNSUPPORTED_TARGET',location:'bin'});
  }
  return {found,unknown};
}
function binNames(manifest) {
  if (!('bin' in manifest)) return [];
  if (typeof manifest.bin === 'string') return typeof manifest.name === 'string' ? [manifest.name.split('/').at(-1)] : null;
  if (manifest.bin && typeof manifest.bin === 'object' && !Array.isArray(manifest.bin)) return Object.keys(manifest.bin);
  return null;
}
function exportNames(manifest) {
  const value=manifest.exports;
  if (value === undefined || value === null) return [];
  if (typeof value === 'string' || Array.isArray(value)) return ['.'];
  if (typeof value !== 'object') return null;
  const keys=Object.keys(value), subpaths=keys.filter(k=>k.startsWith('.'));
  if (subpaths.length && subpaths.length !== keys.length) return null;
  return subpaths.length ? subpaths.filter(key => value[key] !== null) : ['.'];
}

export async function compareArchives(baseFile, candidateFile, patterns = []) {
  if (!Array.isArray(patterns) || patterns.some(p => typeof p !== 'string' || !p || p.startsWith('/') || p.includes('..') || p.includes('\\'))) throw new Error('INVALID_PATTERN');
  const [base, next] = await Promise.all([inspectArchive(baseFile),inspectArchive(candidateFile)]);
  const findings = [...base.unknown,...next.unknown];
  const oldTargets = targets(base.manifest), newTargets = targets(next.manifest);
  findings.push(...oldTargets.unknown,...newTargets.unknown);
  for (const prior of oldTargets.found) {
    const entry = ['main','module','types','typings'].includes(prior.location);
    if ((entry || prior.location.startsWith('exports.')) && !newTargets.found.some(item => item.location === prior.location)) {
      findings.push({code:'DECLARED_TARGET_LOCATION_CHANGED',location:prior.location});
    }
  }
  if (typeof base.manifest.name !== 'string' || base.manifest.name !== next.manifest.name) findings.push({code:'PACKAGE_NAME_MISMATCH'});
  const oldBins=binNames(base.manifest), newBins=binNames(next.manifest);
  if (!oldBins || !newBins) findings.push({code:'BIN_SHAPE_UNKNOWN'});
  else for (const name of oldBins) if (!newBins.includes(name)) findings.push({code:'BIN_ENTRY_REMOVED',name});
  const oldExports=exportNames(base.manifest), newExports=exportNames(next.manifest);
  if (!oldExports || !newExports) findings.push({code:'EXPORT_SHAPE_UNKNOWN'});
  else if ('exports' in next.manifest) { for (const name of oldExports) if (!newExports.includes(name)) findings.push({code:'EXPORT_ENTRY_REMOVED',name}); }
  else if (oldExports.length) findings.push({code:'EXPORT_MAP_REMOVED'});
  for (const [which, data, declared] of [['base',base,oldTargets],['candidate',next,newTargets]]) {
    for (const t of declared.found) {
      if (t.path.includes('*')) {
        findings.push({code:[...data.files].some(f => minimatch(f,t.path,{dot:true})) ? 'WILDCARD_TARGET_UNVERIFIED' : 'UNRESOLVED_WILDCARD',archive:which,...t});
      } else if (!data.files.has(t.path)) findings.push({code:which === 'candidate' ? 'MISSING_DECLARED_TARGET' : 'BASE_MISSING_TARGET',archive:which,...t});
    }
  }
  for (const pattern of patterns) {
    const matched = [...base.files].filter(path => minimatch(path,pattern,{dot:true}));
    if (!matched.length) findings.push({code:'BASE_PATTERN_EMPTY',pattern});
    for (const path of matched) if (!next.files.has(path)) findings.push({code:'PROTECTED_FILE_REMOVED',pattern,path});
  }
  const errors = new Set(['MISSING_DECLARED_TARGET','PROTECTED_FILE_REMOVED','BIN_ENTRY_REMOVED','EXPORT_ENTRY_REMOVED']);
  return {kind:'archive', status:findings.some(f=>errors.has(f.code)) ? 'fail' : findings.length ? 'unknown' : 'pass', findings,
    limitations:['Compares declared targets and explicitly protected paths, not runtime execution or API compatibility.','Symlink targets and export fallbacks are not resolved.']};
}
