// Finds every translatable sentence in the code, for check-translations.mjs
// (docs/localization.md). A sentence is the literal first argument of t(),
// tc(), tx() and txc() in the browser, and of __() and trans_choice() on the
// server.
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { dirname, join, relative } from 'node:path'

export const LOCALES = ['es', 'fr', 'zh_Hans', 'zh_Hant']

/** Sentences Laravel itself translates by their English text. */
const FRAMEWORK = [
  'The given data was invalid.',
  '(and :count more error)',
  '(and :count more errors)',
  'Unauthorized',
  'Forbidden',
  'Not Found',
  'Page Expired',
  'Too Many Requests',
  'Server Error',
  'Service Unavailable',
]

/** Keys of lang/<locale>/*.php, which hold Laravel's own messages by name. */
const NAMED = /^(auth|pagination|passwords|validation)\./

const JS_CALL = /(?<![\w.$])(t|tc|tx|txc)\(\s*/g
const PHP_CALL = /(?<![\w$>:])(__|trans_choice)\(\s*/g

export function files(directory, pattern) {
  return readdirSync(directory).flatMap((name) => {
    const path = join(directory, name)
    if (statSync(path).isDirectory()) return files(path, pattern)
    return pattern.test(name) ? [path] : []
  })
}

/** The string literal starting at `index`, or null when something else is there. */
function literal(source, index) {
  const quote = source[index]
  if (quote !== "'" && quote !== '"') return null
  let value = ''
  for (let i = index + 1; i < source.length; i += 1) {
    const char = source[i]
    if (char === '\\') {
      i += 1
      value += source[i]
    } else if (char === quote) {
      return { value, end: i + 1 }
    } else {
      value += char
    }
  }
  return null
}

/**
 * The calls in one source file: `{ fn, key, line }`, with a null key where the
 * sentence is not a literal, so no check can see it.
 */
export function calls(source, php) {
  // Comments and declarations name the functions without translating.
  const code = source.replace(php ? /\/\*[\s\S]*?\*\/|(?<![:'"])\/\/.*$|\{\{--[\s\S]*?--\}\}/gm : /\/\*[\s\S]*?\*\/|(?<![:'"\w/])\/\/ .*$/gm, (comment) => comment.replace(/[^\n]/g, ' '))
  const found = []
  for (const match of code.matchAll(php ? PHP_CALL : JS_CALL)) {
    if (/function\s+$/.test(code.slice(0, match.index))) continue
    const text = literal(code, match.index + match[0].length)
    const whole = text !== null && /^\s*[,)]/.test(code.slice(text.end))
    found.push({ fn: match[1], key: whole ? text.value : null, line: code.slice(0, match.index).split('\n').length })
  }
  return found
}

/** The files under resources/js that a script loads, itself included. */
function imported(entry, root, seen = new Set()) {
  if (seen.has(entry)) return seen
  seen.add(entry)
  const source = readFileSync(entry, 'utf8')
  for (const [, from, dynamic] of source.matchAll(/(?:from|import)\s+'([^']+)'|import\(\s*'([^']+)'/g)) {
    const target = from ?? dynamic
    const base = target.startsWith('@/') ? join(root, target.slice(2)) : target.startsWith('.') ? join(dirname(entry), target) : null
    if (base === null) continue
    const file = ['', '.ts', '.tsx', '.js', '.jsx', '/index.ts', '/index.tsx'].map((suffix) => base + suffix).find((path) => /\.[jt]sx?$/.test(path) && existsSync(path))
    if (file) imported(file, root, seen)
  }
  return seen
}

/**
 * Every sentence, by the catalog that must hold it, so that a page loads no
 * more than it needs: `` (lang/es.json) for the scripts of any page, `admin`
 * (lang/admin/es.json) for those of admin pages only, `server` for the rest.
 * The server reads all three.
 */
export function collect(root) {
  const js = join(root, 'resources/js')
  const views = files(join(root, 'resources/views'), /\.blade\.php$/)
  const problems = []
  const uses = new Map()

  // A page's scripts are the entries its view names; the admin pages extend layouts/admin.
  const adminView = (source) => /@extends\('layouts\.admin'\)/.test(source)
  const memberFiles = new Set()
  for (const view of views) {
    const source = readFileSync(view, 'utf8')
    if (adminView(source)) continue
    for (const [, entry] of source.matchAll(/'(resources\/js\/[^']+\.[jt]sx?)'/g)) {
      if (existsSync(join(root, entry))) imported(join(root, entry), js, memberFiles)
    }
  }

  const add = (path, source, php, catalog) => {
    for (const { fn, key, line } of calls(source, php)) {
      const where = `${relative(root, path)}:${line}`
      if (key === null) {
        problems.push(`${where} ${fn}() needs a plain string literal as its sentence`)
        continue
      }
      if (php && NAMED.test(key)) continue
      const use = uses.get(key) ?? { key, catalog: 'server', where, plural: false, functions: new Set() }
      if (catalog === '' || use.catalog === 'server') use.catalog = catalog
      use.plural ||= fn === 'tc' || fn === 'txc' || fn === 'trans_choice'
      use.functions.add(fn)
      uses.set(key, use)
    }
  }

  for (const path of files(js, /\.[jt]sx?$/)) {
    if (/\.test\.[jt]sx?$/.test(path) || path.startsWith(join(js, 'lang')) || path === join(js, 'lib/i18n.ts') || path === join(js, 'lib/i18n-rich.ts')) continue
    add(path, readFileSync(path, 'utf8'), false, memberFiles.has(path) ? '' : 'admin')
  }
  for (const path of [...files(join(root, 'app'), /\.php$/), ...files(join(root, 'routes'), /\.php$/), ...views]) {
    add(path, readFileSync(path, 'utf8'), true, 'server')
  }
  for (const key of FRAMEWORK) uses.set(key, uses.get(key) ?? { key, catalog: 'server', where: 'the framework', plural: false, functions: new Set(['__']) })

  return { uses: [...uses.values()], problems }
}
