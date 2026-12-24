<?php

namespace Tests\Unit\Support;

use App\Support\Locales;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LocalesTest extends TestCase
{
    #[TestWith(['es-MX', 'es'])]
    #[TestWith(['FR', 'fr'])]
    #[TestWith(['zh', 'zh_Hans'])]
    #[TestWith(['zh-CN', 'zh_Hans'])]
    #[TestWith(['zh_TW', 'zh_Hant'])]
    #[TestWith(['zh-HK', 'zh_Hant'])]
    #[TestWith(['zh-Hant-HK', 'zh_Hant'])]
    #[TestWith(['zh-Hans-HK', 'zh_Hans'])]
    #[TestWith(['de', null])]
    #[TestWith(['../en', null])]
    #[TestWith(['', null])]
    #[TestWith([null, null])]
    #[TestWith([['es'], null])]
    public function test_it_finds_the_closest_language(mixed $code, ?string $expected): void
    {
        $this->assertSame($expected, Locales::match($code));
    }

    #[TestWith(['en', '12,345.6', 'a, b and c'])]
    #[TestWith(['es', '12.345,6', 'a, b y c'])]
    #[TestWith(['fr', "12\u{202F}345,6", 'a, b et c'])]
    #[TestWith(['zh_Hans', '12,345.6', 'a、b和c'])]
    #[TestWith(['zh_Hant', '12,345.6', 'a、b和c'])]
    public function test_numbers_and_lists_follow_the_language(string $locale, string $number, string $list): void
    {
        app()->setLocale($locale);

        $this->assertSame($number, Locales::number(12345.6, 1));
        $this->assertSame($list, Locales::list(['a', 'b', 'c']));
        $this->assertSame('a', Locales::list(['a']));
        $this->assertSame('', Locales::list([]));
    }

    public function test_chinese_sentences_have_no_space_between_them(): void
    {
        $this->assertSame('One. Two.', Locales::sentences('One.', '', 'Two.'));
        app()->setLocale('zh_Hans');
        $this->assertSame('一。二。', Locales::sentences('一。', '', '二。'));
    }

    /**
     * Laravel answers in English for any rule or message a language lacks, so a
     * framework update that adds one must fail here.
     */
    #[DataProvider('languages')]
    public function test_every_framework_message_is_translated(string $locale): void
    {
        foreach (['validation', 'auth', 'passwords', 'pagination'] as $file) {
            $english = require base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$file}.php");
            unset($english['custom'], $english['attributes']);
            $translated = require lang_path("{$locale}/{$file}.php");
            foreach (array_filter(Arr::dot($english), is_string(...)) as $key => $message) {
                $text = Arr::get($translated, $key);
                $this->assertIsString($text, "lang/{$locale}/{$file}.php has no {$key}.");
                $this->assertSame(self::placeholders($message), self::placeholders($text), "{$locale} {$file}.{$key}");
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function languages(): array
    {
        return ['es' => ['es'], 'fr' => ['fr'], 'zh_Hans' => ['zh_Hans'], 'zh_Hant' => ['zh_Hant']];
    }

    /** @return list<string> */
    private static function placeholders(string $message): array
    {
        preg_match_all('/:[a-z_]+/i', $message, $found);
        $names = array_values(array_unique(array_map(strtolower(...), $found[0])));
        sort($names);

        return $names;
    }
}
