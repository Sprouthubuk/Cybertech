import { test } from 'node:test';
import assert from 'node:assert/strict';
import { safeRedirect } from '../src/lib/redirect.ts';

test('keeps on-site paths', () => {
  assert.equal(safeRedirect('/account/entries?x=1#top'), '/account/entries?x=1#top');
  assert.equal(safeRedirect('/checkout'), '/checkout');
});

test('refuses anything that could leave the site', () => {
  for (const bad of ['https://evil.example', '//evil.example', '/\\evil.example', '/\\/evil.example', '\\\\evil.example',
    'javascript:alert(1)', '/%5Cevil.example', ' /x', '/\t/evil.example', '', null, undefined]) {
    const out = safeRedirect(bad as string);
    assert.ok(out === null || (out.startsWith('/') && !out.startsWith('//')), `${String(bad)} -> ${out}`);
  }
  assert.equal(safeRedirect('//evil.example'), null);
  assert.equal(safeRedirect('/\\evil.example'), null);
});
