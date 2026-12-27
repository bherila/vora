<?php

namespace App\Enums;

/**
 * Why a viewer reported a piece of content. Ordered roughly by severity; the
 * label is shown in the report dialog and the admin review queue.
 */
enum ReportReason: string
{
    case ChildSafety = 'child_safety';
    case NonconsensualIntimate = 'nonconsensual_intimate';
    case Violence = 'violence';
    case Harassment = 'harassment';
    case Hate = 'hate';
    case SelfHarm = 'self_harm';
    case Spam = 'spam';
    case Impersonation = 'impersonation';
    case IntellectualProperty = 'intellectual_property';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::ChildSafety => __('Child sexual abuse or endangerment'),
            self::NonconsensualIntimate => __('Non-consensual intimate imagery'),
            self::Violence => __('Violence or threats'),
            self::Harassment => __('Harassment or bullying'),
            self::Hate => __('Hate speech'),
            self::SelfHarm => __('Self-harm or suicide'),
            self::Spam => __('Spam or scam'),
            self::Impersonation => __('Impersonation'),
            self::IntellectualProperty => __('Intellectual-property violation'),
            self::Other => __('Something else'),
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(static fn (self $c): array => ['value' => $c->value, 'label' => $c->label()], self::cases());
    }
}
