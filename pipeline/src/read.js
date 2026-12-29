import { readFileSync, statSync } from 'node:fs';
import { parseDocument } from 'yaml';

export function readText(path) {
  if (statSync(path).size > 1024 * 1024) throw Error('input too large');
  return readFileSync(path, 'utf8');
}

export function document(path) {
  const text = readText(path);
  const doc = parseDocument(text, { uniqueKeys: true, prettyErrors: false, strict: true });
  if (doc.errors.length || doc.warnings.length) throw Error('invalid or unsupported YAML');
  const data = doc.toJS({ maxAliasCount: 0 });
  if (!data || typeof data !== 'object' || Array.isArray(data)) throw Error('expected a YAML mapping');
  return { data, doc, text };
}

export function lineOf(text, node) {
  return node?.range ? text.slice(0, node.range[0]).split('\n').length : null;
}
