<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * The languages Vora is translated into. PHP, file names and the `locale`
 * cookie use the keys (zh_Hans); HTML uses the BCP 47 form (zh-Hans).
 */
final class Locales
{
    /** Each language's own name, as the language menu shows it. */
    public const NAMES = [
        'en' => 'English',
        'es' => 'Español',
        'fr' => 'Français',
        'zh_Hans' => '简体中文',
        'zh_Hant' => '繁體中文',
    ];

    /**
     * Holds the chosen language in its BCP 47 form. Not encrypted, so the
     * embedded identity provider and page scripts read the same choice; each
     * checks the value against its own list.
     */
    public const COOKIE = 'locale';

    private const COOKIE_MINUTES = 60 * 24 * 365;

    /** Where Chinese is written in traditional characters. */
    private const TRADITIONAL = ['hant', 'tw', 'hk', 'mo'];

    /** The site's own language, whatever the current request uses. */
    public static function default(): string
    {
        return self::match(config('app.default_locale')) ?? 'en';
    }

    /** The supported language closest to a code such as `es-MX`, `zh_TW` or `zh-Hant-HK`, or null. */
    public static function match(mixed $code): ?string
    {
        if (! is_string($code) || preg_match('/^[a-z]{2,3}([-_][a-z0-9]{2,8})*$/i', $code) !== 1) {
            return null;
        }
        $parts = preg_split('/[-_]/', strtolower($code)) ?: [];
        if ($parts[0] === 'zh') {
            // The script decides when both are given: zh-Hans-HK is simplified.
            return ! in_array('hans', $parts, true) && array_intersect($parts, self::TRADITIONAL) !== [] ? 'zh_Hant' : 'zh_Hans';
        }

        return isset(self::NAMES[$parts[0]]) ? $parts[0] : null;
    }

    /** What a visitor chose here before, else the first language their browser asks for that Vora has. */
    public static function forVisitor(Request $request): string
    {
        $chosen = self::match($request->cookies->get(self::COOKIE));
        if ($chosen !== null) {
            return $chosen;
        }
        foreach ($request->getLanguages() as $language) {
            $match = self::match($language);
            if ($match !== null) {
                return $match;
            }
        }

        return self::default();
    }

    /** A language's BCP 47 form, for HTML and headers; the current one by default. */
    public static function htmlLang(?string $locale = null): string
    {
        return str_replace('_', '-', $locale ?? app()->getLocale());
    }

    /** A number written as the current language does: 1,234.5 or 1.234,5. */
    public static function number(float $value, int $decimals = 0): string
    {
        [$point, $thousands] = match (app()->getLocale()) {
            'es' => [',', '.'],
            'fr' => [',', "\u{202F}"],
            default => ['.', ','],
        };

        return number_format($value, $decimals, $point, $thousands);
    }

    /** Whole sentences as one paragraph; Chinese puts no space between them. Empty ones are left out. */
    public static function sentences(string ...$sentences): string
    {
        return implode(self::chinese() ? '' : ' ', array_filter($sentences, static fn (string $sentence): bool => $sentence !== ''));
    }

    /**
     * "a, b and c", as the current language writes it.
     *
     * @param  list<string>  $items
     */
    public static function list(array $items): string
    {
        $last = array_pop($items);

        return $items === []
            ? (string) $last
            : __(':items and :last', ['items' => implode(self::chinese() ? '、' : ', ', $items), 'last' => (string) $last]);
    }

    private static function chinese(): bool
    {
        return str_starts_with(app()->getLocale(), 'zh');
    }

    /** Remembers a language in this browser, on this host only. */
    public static function remember(string $locale): void
    {
        Cookie::queue(Cookie::make(self::COOKIE, self::htmlLang($locale), self::COOKIE_MINUTES, httpOnly: false, sameSite: 'lax'));
    }

    /**
     * The script that hands a page its translations, for `@vite`. It must come
     * before every other script; English needs none, because the English
     * sentences are in the code.
     *
     * @return list<string>
     */
    public static function scripts(string $catalog = ''): array
    {
        $locale = app()->getLocale();

        return $locale === 'en' || ! isset(self::NAMES[$locale]) ? [] : ["resources/js/lang/{$catalog}{$locale}.ts"];
    }
}
