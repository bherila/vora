<?php

namespace App\Enums;

enum ViewAsMode: string
{
    case Public = 'public';
    case Follower = 'follower';

    public function audienceDescription(): string
    {
        return match ($this) {
            self::Public => __("someone who doesn't follow you"),
            self::Follower => __('someone who follows you'),
        };
    }
}
