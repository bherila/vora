<?php

namespace App\Services\Uploads\Destinations;

use App\Enums\UploadDestinationKind;

/**
 * The strategy for each upload destination kind, and the request rules that
 * follow from what each one declares.
 */
final class UploadDestinations
{
    /**
     * Request fields that only some destinations take; each strategy's
     * allowedFields() names the ones it does.
     */
    public const KIND_FIELDS = ['character_id', 'audience', 'audience_user_ids', 'discoverable', 'interest_ids', 'announce', 'privacy_edits'];

    public static function for(UploadDestinationKind $kind): UploadDestinationStrategy
    {
        return app(match ($kind) {
            UploadDestinationKind::Profile => ProfileDestination::class,
            UploadDestinationKind::Event => EventDestination::class,
            UploadDestinationKind::Collection => CollectionDestination::class,
        });
    }

    /** @return list<UploadDestinationStrategy> */
    public static function all(): array
    {
        return array_map(self::for(...), UploadDestinationKind::cases());
    }

    /**
     * Rules for `destination.ulid`, from each kind's ulidRule().
     *
     * @return list<string>
     */
    public static function ulidRules(): array
    {
        $rules = ['nullable'];
        foreach (['required_if' => DestinationUlid::Required, 'prohibited_if' => DestinationUlid::Prohibited] as $rule => $ulid) {
            $kinds = self::kindsWhere(fn (UploadDestinationStrategy $strategy): bool => $strategy->ulidRule() === $ulid);
            if ($kinds !== []) {
                $rules[] = $rule.':destination.kind,'.implode(',', $kinds);
            }
        }
        $rules[] = 'ulid';

        return $rules;
    }

    /**
     * The kinds whose strategy takes $field.
     *
     * @return list<string>
     */
    public static function kindsAllowing(string $field): array
    {
        return self::kindsWhere(fn (UploadDestinationStrategy $strategy): bool => in_array($field, $strategy->allowedFields(), true));
    }

    /** A rule refusing $field for every destination kind that does not take it. */
    public static function fieldRule(string $field): string
    {
        $kinds = self::kindsAllowing($field);

        return $kinds === [] ? 'prohibited' : 'prohibited_unless:destination.kind,'.implode(',', $kinds);
    }

    /**
     * @param  callable(UploadDestinationStrategy): bool  $test
     * @return list<string>
     */
    private static function kindsWhere(callable $test): array
    {
        return array_values(array_map(
            fn (UploadDestinationStrategy $strategy): string => $strategy->kind()->value,
            array_filter(self::all(), $test),
        ));
    }
}
