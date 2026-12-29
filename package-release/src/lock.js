import { readFile, stat } from 'node:fs/promises';

async function readLock(file) {
  if ((await stat(file)).size > 16 * 1024 * 1024) throw new Error('LOCK_LIMIT');
  const data = JSON.parse(await readFile(file,'utf8'));
  if (data.lockfileVersion !== 3 || !data.packages || typeof data.packages !== 'object' || Array.isArray(data.packages) || !data.packages['']) throw new Error('UNSUPPORTED_LOCKFILE');
  return data.packages;
}
function matches(list, value) {
  if (!Array.isArray(list) || !list.length || list.some(x => typeof x !== 'string' || !x)) return null;
  const allow = list.filter(x => !x.startsWith('!')), deny = list.filter(x => x.startsWith('!')).map(x => x.slice(1));
  return !deny.includes(value) && (!allow.length || allow.includes(value));
}
function location(packages, owner, name) {
  const paths = [];
  let current=owner;
  while (current) {
    paths.push(current + '/node_modules/' + name);
    const at=current.lastIndexOf('/node_modules/');
    current=at<0?'':current.slice(0,at);
  }
  paths.push('node_modules/' + name);
  return paths.find(p => Object.hasOwn(packages,p));
}
export async function compareLocks(baseFile, candidateFile, targets) {
  if (!Array.isArray(targets) || !targets.length || targets.some(t => !t || typeof t.os !== 'string' || typeof t.cpu !== 'string' || !t.os || !t.cpu || (t.libc !== undefined && typeof t.libc !== 'string'))) throw new Error('INVALID_TARGET');
  const [base, next] = await Promise.all([readLock(baseFile),readLock(candidateFile)]);
  const findings = [], covered = targets.map(()=>0);
  for (const [path, owner] of Object.entries(base)) {
    if (!owner || typeof owner !== 'object' || !owner.optionalDependencies || typeof owner.optionalDependencies !== 'object') continue;
    const later = next[path];
    if (!later) {
      const rootName=path.startsWith('node_modules/') ? path.slice(13) : null;
      const categories=['dependencies','devDependencies','optionalDependencies'];
      const declaredBefore=rootName && categories.some(k=>Object.hasOwn(base[''][k] ?? {},rootName));
      const declaredAfter=rootName && categories.some(k=>Object.hasOwn(next[''][k] ?? {},rootName));
      if (!declaredBefore || declaredAfter) findings.push({code:'OWNER_RECORD_MISSING',owner:path});
      continue;
    }
    if (typeof owner.version !== 'string' || typeof later.version !== 'string') {
      findings.push({code:'OWNER_VERSION_UNKNOWN',owner:path}); continue;
    }
    if (owner.version !== later.version) {
      findings.push({code:'OWNER_VERSION_CHANGED',owner:path,base:owner.version ?? null,candidate:later.version ?? null});
      continue;
    }
    for (const name of Object.keys(owner.optionalDependencies)) {
      const oldPath = location(base,path,name), old = oldPath && base[oldPath];
      if (!old) { findings.push({code:'BASE_OPTIONAL_MISSING',owner:path,package:name}); continue; }
      if (!Array.isArray(old.os) || !Array.isArray(old.cpu)) {
        findings.push({code:'PLATFORM_METADATA_MISSING',owner:path,package:name}); continue;
      }
      for (const [targetIndex,target] of targets.entries()) {
        const os = matches(old.os,target.os), cpu = matches(old.cpu,target.cpu);
        if (os === null || cpu === null) { findings.push({code:'PLATFORM_METADATA_INVALID',owner:path,package:name}); break; }
        if (!os || !cpu) continue;
        if (old.libc && target.os === 'linux') {
          if (!target.libc) { findings.push({code:'TARGET_LIBC_UNKNOWN',owner:path,package:name,target}); continue; }
          const libc=matches(old.libc,target.libc);
          if (libc === null) { findings.push({code:'PLATFORM_METADATA_INVALID',owner:path,package:name}); continue; }
          if (!libc) continue;
        }
        covered[targetIndex]++;
        if (!later.optionalDependencies || !Object.hasOwn(later.optionalDependencies,name)) {
          findings.push({code:'OPTIONAL_DECLARATION_REMOVED',owner:path,package:name,target}); continue;
        }
        const newPath=location(next,path,name), current=newPath && next[newPath];
        if (!current) findings.push({code:'PLATFORM_RECORD_MISSING',owner:path,package:name,target});
        else if (current.version !== old.version) findings.push({code:'PLATFORM_VERSION_CHANGED',owner:path,package:name,target});
        else {
          const nextOs=matches(current.os,target.os), nextCpu=matches(current.cpu,target.cpu);
          let nextLibc=true;
          if (target.os === 'linux' && (old.libc || current.libc)) {
            nextLibc=target.libc && current.libc ? matches(current.libc,target.libc) : null;
          }
          if (nextOs !== true || nextCpu !== true || nextLibc !== true) {
            findings.push({code:'CANDIDATE_PLATFORM_METADATA_UNCERTAIN',owner:path,package:name,target});
          }
        }
      }
    }
  }
  if (!Object.values(base).some(p=>p && p.optionalDependencies && Object.keys(p.optionalDependencies).length)) findings.push({code:'BASE_NO_OPTIONAL_DECLARATIONS'});
  for (const [i,n] of covered.entries()) if (!n) findings.push({code:'TARGET_UNCOVERED',target:targets[i]});
  return {kind:'lockfile',status:findings.some(f=>f.code==='PLATFORM_RECORD_MISSING')?'fail':findings.length?'unknown':'pass',findings,
    limitations:['Only lockfile v3 and previously declared optional dependencies with explicit OS and CPU are compared.','A pass does not prove installation or native binary execution on any platform.']};
}
