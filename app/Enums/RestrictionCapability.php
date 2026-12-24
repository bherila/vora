<?php

namespace App\Enums;

enum RestrictionCapability: string
{
    case MediaUpload = 'media.upload';
    case MediaView = 'media.view';
    case CommentCreate = 'comment.create';

    public function label(): string
    {
        return match ($this) {
            self::MediaUpload => __('Media uploads'),
            self::MediaView => __('Media viewing'),
            self::CommentCreate => __('Commenting'),
        };
    }
}
