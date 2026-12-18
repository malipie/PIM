// @vitest-environment node
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { parseSync, Visitor } from 'vite';
import { expect, test } from 'vitest';

const edge = readFileSync(
  resolve(import.meta.dirname, '../../../docker/caddy/Caddyfile.site'),
  'utf8',
);
const patterns = [...edge.matchAll(/^\s*~\(\?i\)(\S+) yes$/gm)].map(
  ([, pattern]) => new RegExp(pattern ?? '', 'i'),
);
const servesApp = (path: string) => patterns.some((pattern) => pattern.test(path));

test('production edge recognises every concrete React Router path', () => {
  const app = readFileSync(resolve(import.meta.dirname, 'App.tsx'), 'utf8');
  const { program, errors } = parseSync('App.tsx', app);
  expect(errors).toEqual([]);

  const parents = [''];
  const paths = new Set(['/']);
  new Visitor({
    JSXElement({ openingElement: { name, attributes } }) {
      if (name.type !== 'JSXIdentifier' || name.name !== 'Route') return;

      const path = attributes.find(
        (attribute) =>
          attribute.type === 'JSXAttribute' &&
          attribute.name.type === 'JSXIdentifier' &&
          attribute.name.name === 'path',
      );
      let fullPath = parents.at(-1) ?? '';
      if (path?.type === 'JSXAttribute') {
        const value = path.value?.type === 'Literal' ? path.value.value : undefined;
        if (typeof value !== 'string') throw new Error('Expected a literal React Router path');
        if (value !== '*') {
          fullPath = value.startsWith('/') ? value : `${fullPath}/${value}`;
          paths.add(fullPath.replace(/:[\w-]+/g, 'sample-id'));
        }
      }
      parents.push(fullPath);
    },
    'JSXElement:exit'({ openingElement: { name } }) {
      if (name.type === 'JSXIdentifier' && name.name === 'Route') parents.pop();
    },
  }).visit(program);

  expect([...paths].filter((path) => !servesApp(path))).toEqual([]);
});

test.each([
  '/ONBOARDING',
  '/apps/api/config/packages/api_platform.yaml',
  '/dashboard/missing',
  '/settings/users/id/missing',
  '/assets/missing.js',
  '/robots.txt',
])('production edge keeps %s outside the app fallback', (path) => {
  expect(servesApp(path)).toBe(false);
});
