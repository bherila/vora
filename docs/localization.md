# Localization

Vora is in English, Spanish, French, Simplified Chinese and Traditional Chinese:
every member and admin page, validation and error messages, and notifications.

## Which language a person sees

The first of these that Vora has (`App\Support\Locales`):

1. The language saved on the account (`users.locale`).
2. The one chosen in this browser, in the `locale` cookie.
3. The browser's own languages (`Accept-Language`).
4. The site's default, `APP_LOCALE`.

The language menu is in the footer and in **Settings → Account**. It saves the
choice in the cookie, and on the account of a signed-in person. A first sign-in
saves the language in use, because a notification is written when there is no
browser to ask. The page loads again after a change.

The cookie is shared with the embedded identity provider, so it is not encrypted.
It holds the HTML form of the code (`zh-Hans`); PHP and file names use an
underscore (`zh_Hans`). Always read either through `Locales::match()`.

## What stays as written

- What people write: posts, comments, messages, names, stories, captions,
  Event details. Nothing is translated automatically.
- What an operator writes: the site's name, interests, locations, legal and home
  pages. Set `APP_LOCALE` to the language these are in. Vora's built-in legal
  pages are only in English, and are marked as English on every page.
- Stored system text, such as audit log details and the outcome of a report. It is
  stored in English; the common ones are translated when shown.
- Parts that come from packages: the passkey section in Settings and the invite
  tree follow the page's language once `bwh-auth` has the translations.
- API operation names and JSON keys, and command-line output.

## Writing text

The English sentence is the key, so the code reads as English and a sentence with
no translation falls back to it.

| Where | One sentence | With a number |
| --- | --- | --- |
| React, TypeScript | `t('Delete :name?', { name })` | `tc(':count photo\|:count photos', count)` |
| React, with elements in it | `tx('Read <a>the guide</a>.', { a: (text) => <a href="…">{text}</a> })` | `txc(…)` |
| PHP, Blade | `__('Delete :name?', ['name' => $name])` | `trans_choice(':count photo\|:count photos', $count)` |

- Write whole sentences. Word order differs between languages, so never join a
  sentence from parts, and never put an English verb or noun in a placeholder.
- The key has to be a literal string, so the checks can see it. For a set of values, write
  a `match` or a map whose entries each call `t()` or `__()`.
- A key has one meaning. Other languages use different words for "Report" the
  button and "Report" the noun, so give the second one its own English:
  "Report" and "Abuse report", "Post" and "Feed post".
- Never show or compare a stored value such as `approved` as text; map it to a
  label. Compare values, not labels, which differ between languages.
- `tc()` puts the number in as `:count` itself, written for the reader's locale.
- Dates and numbers use `formatLocale()` and `formatNumber()` in the browser and
  `Locales::number()` on the server. Lists use `formatList()` and `Locales::list()`.
- A validation message names its field from `attributes` in
  `lang/<locale>/validation.php`; add a new field there.
- Give a language other than the page's its own `lang` attribute.

## The files

A page loads only the sentences it can show:

| File | Holds the sentences of |
| --- | --- |
| `lang/<locale>.json` | scripts that any page may load |
| `lang/admin/<locale>.json` | scripts of admin pages only |
| `lang/server/<locale>.json` | PHP and Blade; never sent to the browser as a file |
| `lang/<locale>/*.php` | Laravel's own messages, by name |

After adding or changing a sentence:

1. Add its translation in all four languages, to any of the three JSON files.
2. Run `pnpm run lint:translations --fix`, which moves each sentence to the right file,
   sorts them, and removes the ones no longer used.

`pnpm run lint` fails when a sentence has no translation, when a translation has
other placeholders or tags than its key, and (`vora/translated-text`) when a component has
words outside `t()`. `LocalesTest` fails when Laravel adds a message that a
language lacks.

## Style

- **Spanish**: neutral Latin American, *tú*.
- **French**: *vous*, with a narrow no-break space before `? ! ;` and a no-break
  space before `:` and inside « ».
- **Chinese**: 你, full-width punctuation, a space between Chinese and Latin
  letters or digits. Traditional uses Taiwan's terms (影片, 網路, 登入).
- Use the same words as the sign-in pages, which come from auth-manager.

| English | Spanish | French | Simplified | Traditional |
| --- | --- | --- | --- | --- |
| Feed | Novedades | Fil | 动态 | 動態 |
| Post | Publicación | Publication | 帖子 | 貼文 |
| Your media | Tu contenido | Vos médias | 你的媒体 | 你的媒體 |
| Persona | Identidad | Identité | 分身 | 分身 |
| Follow | Seguir | Suivre | 关注 | 追蹤 |
| Report | Denunciar | Signaler | 举报 | 檢舉 |
| Suspend (ban) | Suspender | Suspendre | 封禁 | 停權 |
| Appeal | Apelación | Appel | 申诉 | 申訴 |
| Passkey | Llave de acceso | Clé d’accès | 通行密钥 | 密碼金鑰 |

The translations were written with Claude and have not been checked by a fluent
reader. Corrections are changes to the JSON files alone.
