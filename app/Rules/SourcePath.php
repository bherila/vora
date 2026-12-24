<?php

namespace App\Rules;

use App\Support\Locales;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Normalizer;

/**
 * A file's path relative to the folder its owner chose, as the browser reports
 * it (`webkitRelativePath`, or the dropped folder's entries): `/`-separated,
 * relative, at most 1024 characters in at most 32 segments.
 *
 * It must already be NFC. The client normalises before sending, and the
 * server refuses anything else rather than rewriting it, so what is stored is
 * exactly what was sent and one path never has two spellings. Control
 * characters, backslashes, empty segments (a leading, trailing or doubled
 * `/`) and `.` or `..` segments are refused, so a later consumer cannot read
 * it as anything but a plain relative path.
 */
final class SourcePath implements ValidationRule
{
    public const MAX_CHARACTERS = 1024;

    public const MAX_SEGMENTS = 32;

    // Laravel otherwise skips validation of strings made up of whitespace,
    // including tabs and newlines.
    public bool $implicit = true;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }
        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8')) {
            $fail(__('The :attribute must be a folder-relative path.'));

            return;
        }
        if (mb_strlen($value) > self::MAX_CHARACTERS) {
            $fail(__('The :attribute may not be longer than :max characters.', ['max' => Locales::number(self::MAX_CHARACTERS)]));

            return;
        }
        if (Normalizer::isNormalized($value, Normalizer::FORM_C) !== true) {
            $fail(__('The :attribute must be Unicode NFC.'));

            return;
        }
        if (preg_match('/\p{Cc}/u', $value) === 1 || str_contains($value, '\\')) {
            $fail(__('The :attribute may not contain control characters or backslashes.'));

            return;
        }
        $segments = explode('/', $value);
        if (count($segments) > self::MAX_SEGMENTS) {
            $fail(__('The :attribute may not have more than :max segments.', ['max' => self::MAX_SEGMENTS]));

            return;
        }
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                $fail(__('The :attribute must be relative, without empty, "." or ".." segments.'));

                return;
            }
        }
    }
}
