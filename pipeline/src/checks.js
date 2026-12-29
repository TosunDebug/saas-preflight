import { minimatch } from 'minimatch';
import { document, lineOf } from './read.js';

const list = x => typeof x === 'string' ? [x] : Array.isArray(x) && x.every(s => typeof s === 'string') ? x : null;
function matchPaths(paths, patterns, ignore) {
  if (!patterns || patterns.some(p => !p || /[\[\]{}+?@()\\]/.test(p) || p === '!' || (ignore && p.startsWith('!'))) || patterns.every(p => p.startsWith('!'))) return null;
  if (!paths.length) return null;
  const matches = path => {
    let result = false;
    for (const pattern of patterns) {
      const negative = pattern.startsWith('!');
      if (minimatch(path, negative ? pattern.slice(1) : pattern, { dot: true, nonegate: true, nocomment: true, noext: true })) result = !negative;
    }
    return result;
  };
  return ignore ? !paths.every(matches) : paths.some(matches);
}

export function previewChecks(file, event, changedPaths, required) {
  if (!['pull_request', 'merge_group'].includes(event) || !Array.isArray(changedPaths) || !changedPaths.every(x => typeof x === 'string' && x && !x.startsWith('/') && !x.split('/').includes('..')) ||
      !Array.isArray(required) || !required.length || !required.every(x => typeof x === 'string' && x)) throw Error('invalid arguments');
  const { data, doc, text } = document(file);
  const trigger = data.on;
  let eventSpec;
  if (typeof trigger === 'string') eventSpec = trigger === event ? {} : null;
  else if (Array.isArray(trigger)) eventSpec = trigger.includes(event) ? {} : null;
  else if (trigger && typeof trigger === 'object') eventSpec = Object.hasOwn(trigger, event) ? (trigger[event] ?? {}) : null;
  else throw Error('invalid workflow trigger');
  let state = 'possible', reason = 'event is declared';
  if (eventSpec === null) { state = 'not_created'; reason = 'event is not declared'; }
  else if (typeof eventSpec !== 'object' || Array.isArray(eventSpec)) { state = 'unknown'; reason = 'event filter is unsupported'; }
  else if (Object.keys(eventSpec).some(k => !['paths','paths-ignore'].includes(k)) || ('paths' in eventSpec && 'paths-ignore' in eventSpec)) {
    state = 'unknown'; reason = 'event filters need more context';
  } else if (event === 'merge_group' && ('paths' in eventSpec || 'paths-ignore' in eventSpec)) {
    state = 'unknown'; reason = 'merge_group path filtering is unsupported';
  } else if ('paths' in eventSpec || 'paths-ignore' in eventSpec) {
    const ignore = 'paths-ignore' in eventSpec;
    const result = matchPaths(changedPaths, list(eventSpec[ignore ? 'paths-ignore' : 'paths']), ignore);
    if (result === null) { state = 'unknown'; reason = 'path patterns or changed paths are unavailable'; }
    else if (!result) { state = 'not_created'; reason = 'workflow path filter does not match'; }
  }
  if (!data.jobs || typeof data.jobs !== 'object' || Array.isArray(data.jobs)) throw Error('invalid workflow jobs');
  const jobs = Object.entries(data.jobs).map(([id, job]) => {
    const name = typeof job?.name === 'string' ? job.name : id;
    const dynamic = name.includes('${{') || (job?.name !== undefined && typeof job.name !== 'string') || Boolean(job?.strategy?.matrix) || Boolean(job?.uses) || !job || typeof job !== 'object' || Array.isArray(job);
    return { id, name, dynamic, conditional: typeof job?.if !== 'undefined', line: lineOf(text, doc.getIn(['jobs', id], true)) };
  });
  const checks = required.map(name => {
    const candidates = jobs.filter(j => j.name === name || (typeof data.name === 'string' && data.name + ' / ' + j.name === name));
    if (state === 'not_created') return { name, status: 'not_created', reason, matches: candidates.map(j => ({ id: j.id, line: j.line })) };
    if (state === 'unknown') return { name, status: 'unknown', reason, matches: candidates.map(j => ({ id: j.id, line: j.line })) };
    if (candidates.length !== 1 || candidates[0].dynamic || candidates[0].conditional || jobs.some(j => j.dynamic && !candidates.includes(j)))
      return { name, status: 'unknown', reason: 'name, matrix or job condition needs evaluation', matches: candidates.map(j => ({ id: j.id, line: j.line })) };
    return { name, status: 'possible', reason: 'a static job may report this check', matches: candidates.map(j => ({ id: j.id, line: j.line })) };
  });
  return { schemaVersion: 1, event, workflow: { status: state, reason }, checks,
    limitations: ['Offline preview only; no branch protection, live diff, check conclusion or expression evaluation is verified.'] };
}
