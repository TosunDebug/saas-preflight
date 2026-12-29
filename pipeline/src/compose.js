import { isMap, isScalar, isSeq } from 'yaml';
import { document, lineOf, readText } from './read.js';

const namePattern = /^[A-Za-z_][A-Za-z0-9_]*$/;
function containsInterpolation(value) {
  for (let i = 0; i < value.length; i++) {
    if (value[i] !== '$') continue;
    if (value[i + 1] === '$') { i++; continue; }
    if (value[i + 1] === '{' || /[A-Za-z_]/.test(value[i + 1] ?? '')) return true;
  }
  return false;
}
function envNames(file) {
  const names = new Set();
  let complete = true;
  for (const line of readText(file).split(/\r?\n/)) {
    if (/^\s*(?:#|$)/.test(line)) continue;
    const match = /^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=/.exec(line);
    if (match) names.add(match[1]); else complete = false;
  }
  return { names, complete };
}
function expressions(value) {
  const found = [];
  for (let i = 0; i < value.length; i++) {
    if (value[i] !== '$') continue;
    if (value[i + 1] === '$') { i++; continue; }
    const tail = value.slice(i);
    if (tail[1] === '{') {
      const m = /^\$\{([A-Za-z_][A-Za-z0-9_]*)(?:(:?[-+?])([^{}]*))?\}/.exec(tail);
      if (!m) { found.push({ status: 'unsupported_expression' }); continue; }
      found.push({ name: m[1], operator: m[2] ?? null, valueDependent: Boolean(m[2]?.startsWith(':')) });
      if (m[3] && containsInterpolation(m[3])) found.push({ status: 'unsupported_expression' });
      i += m[0].length - 1;
    } else {
      const m = /^\$([A-Za-z_][A-Za-z0-9_]*)/.exec(tail);
      if (m) { found.push({ name: m[1], operator: null, valueDependent: false }); i += m[0].length - 1; }
    }
  }
  return found;
}
function scalars(node, visit) {
  if (isScalar(node)) { if (typeof node.value === 'string') visit(node); }
  else if (isSeq(node)) for (const item of node.items) scalars(item, visit);
  else if (isMap(node)) for (const item of node.items) scalars(item.value, visit);
}
function runtimeUsage(services, name) {
  if (!services || typeof services !== 'object' || Array.isArray(services)) return [];
  return Object.entries(services).filter(([service]) => /^[A-Za-z0-9][A-Za-z0-9_.-]*$/.test(service)).map(([service, spec]) => {
    const environment = spec && typeof spec === 'object' ? spec.environment : undefined;
    const explicit = Array.isArray(environment) ? environment.some(x => typeof x === 'string' && x.split('=', 1)[0] === name)
      : Boolean(environment && typeof environment === 'object' && Object.hasOwn(environment, name));
    return { service, environmentDeclared: explicit, serviceEnvFilePresent: Boolean(spec && typeof spec === 'object' && spec.env_file) };
  });
}
export function explainCompose(file, files, shellNames) {
  if (!Array.isArray(files) || files.length > 2 || !Array.isArray(shellNames) || !shellNames.every(n => typeof n === 'string' && namePattern.test(n))) throw Error('invalid arguments');
  const { data, doc, text } = document(file);
  const supplied = files.map(envNames), shell = new Set(shellNames), variables = [];
  const opaque = data.include !== undefined || data.extends !== undefined || Object.values(data.services ?? {}).some(service => service && typeof service === 'object' && service.extends !== undefined);
  scalars(doc.contents, node => {
    for (const item of expressions(node.value)) {
      const line = lineOf(text, node);
      if (!item.name) { variables.push({ status: 'unknown', reason: 'unsupported interpolation expression', line }); continue; }
      let source = shell.has(item.name) ? 'shell' : 'not_seen';
      if (source === 'not_seen') for (let i = 0; i < supplied.length; i++) if (supplied[i].names.has(item.name)) source = 'env_file_' + (i + 1);
      variables.push({ name: item.name, line, source, operator: item.operator, valueDependent: item.valueDependent,
        sourceCertainty: supplied.some(e => !e.complete) || opaque ? 'unknown' : 'supplied_sources_only',
        runtime: runtimeUsage(data.services, item.name) });
    }
  });
  return { schemaVersion: 1, variables, limitations: ['Values are never returned. Names in explicitly supplied env files and shell only; automatic .env discovery was not performed.',
    'Service env_file contents and image defaults were not read. Includes, extends, merging and nested expressions require separate evaluation.'] };
}
