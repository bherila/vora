<?php

namespace App\Enums;

/**
 * Admin review state for user-submitted content. Reusable across media and any
 * future moderated content via the Moderatable trait. This status is internal:
 * it must never be exposed to the uploader.
 */
enum ModerationStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    // Media only. Both states exclude the upload from every approved listing.
    case Hidden = 'hidden';
    case Requested = 'requested';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending review'),
            self::Approved => __('Approved'),
            self::Hidden => __('Hidden by admin'),
            self::Requested => __('Review requested'),
            self::Rejected => __('Rejected'),
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
