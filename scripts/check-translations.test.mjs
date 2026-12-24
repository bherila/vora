import assert from 'node:assert/strict'
import { test } from 'node:test'

import { check, translationProblem } from './check-translations.mjs'
import { calls, LOCALES } from './translation-keys.mjs'

const use = (key, over = {}) => ({ key, catalog: '', where: 'a.tsx:1', plural: false, functions: new Set(['t']), ...over })
const catalogs = (files) => Object.fromEntries(LOCALES.map((locale) => [locale, { '': {}, admin: {}, server: {}, ...structuredClone(files) }]))

void test('finds the literal sentences of a script, and reports the others', () => {
  const source = "// t('a comment')\nt('Hello :name', { name })\ntc('one|many', 2)\nt(title)\nsplit('x')\nt('It\\'s here')"

  assert.deepEqual(calls(source, false).map(({ fn, key, line }) => [fn, key, line]), [
    ['t', 'Hello :name', 2],
    ['tc', 'one|many', 3],
    ['t', null, 4],
    ['t', "It's here", 6],
  ])
})

void test('finds the sentences of PHP and Blade', () => {
  assert.deepEqual(calls("{{-- __('no') --}}{{ __('Yes') }} trans_choice(':count day|:count days', $n)", true).map(({ key }) => key), ['Yes', ':count day|:count days'])
})

void test('a translation keeps the placeholders, the tags and the number of forms', () => {
  assert.equal(translationProblem(use('Hello :name'), 'es', 'Hola, :name'), null)
  assert.match(translationProblem(use('Hello :name'), 'es', 'Hola'), /placeholders none/)
  assert.match(translationProblem(use('Read <a>this</a>'), 'fr', 'Lire ceci'), /tags none/)
  assert.match(translationProblem(use('Hello'), 'fr', ' '), /empty/)

  const days = use(':count day|:count days', { plural: true })
  assert.equal(translationProblem(days, 'es', ':count día|:count días'), null)
  assert.equal(translationProblem(days, 'zh_Hans', ':count 天'), null)
  assert.match(translationProblem(days, 'es', ':count días'), /1 plural form/)
  assert.match(translationProblem(days, 'zh_Hant', ':count 天|:count 天'), /2 plural form/)
  // Both English numbers read alike here, but not the Spanish ones.
  assert.equal(translationProblem(use(':count selected', { plural: true }), 'es', ':count seleccionado|:count seleccionados'), null)
})

void test('reports missing sentences, and says which ones --fix can move or remove', () => {
  const { problems, fixed } = check([use('Save'), use('Ban', { catalog: 'admin' }), use('New')], catalogs({ '': { Save: 's', Ban: 'b', Old: 'o' } }))
  const spanish = problems.filter(({ text }) => /^es:|es\.json/.test(text))

  assert.deepEqual(spanish.filter(({ fixable }) => !fixable).map(({ text }) => text), ['es: "New" (a.tsx:1) has no translation'])
  assert.equal(spanish.filter(({ fixable }) => fixable).length, 3)
  assert.deepEqual(fixed.es, { '': { Save: 's' }, admin: { Ban: 'b' }, server: {} })
})
