// Checks the translation files against the code (docs/localization.md): every
// sentence is in every language, in the file its readers load, with the same
// placeholders and tags. With --fix it sorts the files, moves sentences
// between them and removes the ones nothing uses; the rest needs a translator.
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join, relative } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

import { collect, LOCALES } from './translation-keys.mjs'

const CATALOGS = ['', 'admin', 'server']

const placeholders = (text) => [...new Set(text.match(/:[a-z][A-Za-z0-9_]*/g) ?? [])].toSorted((a, b) => a.localeCompare(b)).join(' ')
const tags = (text) => (text.match(/<\/?[a-z][a-z0-9]*>/g) ?? []).toSorted((a, b) => a.localeCompare(b)).join('')

/** What is wrong with one translation, or null. */
export function translationProblem(use, locale, text) {
  if (text.trim() === '') return 'is empty'
  const sources = use.plural ? use.key.split('|') : [use.key]
  const forms = use.plural ? text.split('|') : [text]
  // Chinese has one form for every number; Spanish and French may need two
  // where the English sentence reads the same for one and many.
  if (locale.startsWith('zh') ? forms.length !== 1 && use.plural : forms.length > 2 || forms.length < sources.length) {
    return `has ${forms.length} plural form(s)`
  }
  for (const [index, form] of forms.entries()) {
    const source = forms.length === 1 ? sources.at(-1) : sources[Math.min(index, sources.length - 1)]
    if (placeholders(form) !== placeholders(source)) return `has the placeholders ${placeholders(form) || 'none'} instead of ${placeholders(source) || 'none'}`
    if (tags(form) !== tags(source)) return `has the tags ${tags(form) || 'none'} instead of ${tags(source) || 'none'}`
  }
  return null
}

/** Compares the catalogs, `{ locale: { catalog: { key: text } } }`, with the code's sentences. */
export function check(uses, catalogs) {
  const problems = []
  const fixed = {}
  for (const locale of LOCALES) {
    const files = catalogs[locale]
    const known = Object.assign({}, ...CATALOGS.toReversed().map((catalog) => files[catalog]))
    fixed[locale] = Object.fromEntries(CATALOGS.map((catalog) => [catalog, {}]))
    for (const use of uses.toSorted((a, b) => (a.key < b.key ? -1 : 1))) {
      const text = known[use.key]
      const name = `${locale}: "${use.key}" (${use.where})`
      if (text === undefined) {
        problems.push({ text: `${name} has no translation`, fixable: false })
        continue
      }
      fixed[locale][use.catalog][use.key] = text
      const problem = translationProblem(use, locale, text)
      if (problem) problems.push({ text: `${name} ${problem}`, fixable: false })
    }
    for (const catalog of CATALOGS) {
      const file = join('lang', catalog, `${locale}.json`)
      for (const key of Object.keys(files[catalog])) {
        if (!(key in fixed[locale][catalog])) problems.push({ text: `${file}: "${key}" is not used by these pages`, fixable: true })
      }
      for (const key of Object.keys(fixed[locale][catalog])) {
        if (!(key in files[catalog])) problems.push({ text: `${file}: "${key}" is in another file`, fixable: true })
      }
    }
  }
  return { problems, fixed }
}

/** The menu's languages have to be the server's. */
function menuProblems(root) {
  const pairs = (path, pattern) => [...readFileSync(join(root, path), 'utf8').matchAll(pattern)].map(([, code, name]) => `${code.replace('_', '-')} ${name}`).join(', ')
  const server = pairs('app/Support/Locales.php', /^ {8}'(\w+)' => '([^']+)',$/gm)
  const menu = pairs('resources/js/components/language-picker.tsx', /\{ code: '([\w-]+)', name: '([^']+)' \}/g)
  return server === menu ? [] : [{ text: `The language menu has ${menu}, but app/Support/Locales.php has ${server}`, fixable: false }]
}

function main() {
  const root = join(dirname(fileURLToPath(import.meta.url)), '..')
  const fix = process.argv.includes('--fix')
  const { uses, problems: unreadable } = collect(root)
  const path = (locale, catalog) => join(root, 'lang', catalog, `${locale}.json`)
  const catalogs = Object.fromEntries(LOCALES.map((locale) => [locale, Object.fromEntries(CATALOGS.map((catalog) => [catalog, JSON.parse(readFileSync(path(locale, catalog), 'utf8'))]))]))
  const { problems, fixed } = check(uses, catalogs)
  const all = [...unreadable.map((text) => ({ text, fixable: false })), ...problems, ...menuProblems(root)]

  if (fix) {
    for (const locale of LOCALES) {
      for (const catalog of CATALOGS) {
        mkdirSync(dirname(path(locale, catalog)), { recursive: true })
        writeFileSync(path(locale, catalog), `${JSON.stringify(fixed[locale][catalog], null, 4)}\n`)
      }
    }
  }

  const left = fix ? all.filter((problem) => !problem.fixable) : all
  for (const problem of left) console.error(problem.text)
  if (left.length === 0) {
    console.log(`Translations: ${uses.length} sentences in ${LOCALES.length} languages.`)
    return
  }
  const command = `node ${relative(process.cwd(), fileURLToPath(import.meta.url))} --fix`
  console.error(`${left.length} translation problem(s). ${left.some((problem) => problem.fixable) ? `Run ${command} to sort, move and remove sentences. ` : ''}See docs/localization.md.`)
  process.exitCode = 1
}

if (import.meta.url === pathToFileURL(process.argv[1]).href) main()
