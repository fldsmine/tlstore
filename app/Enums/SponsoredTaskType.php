<?php

namespace App\Enums;

/**
 * The social surface a sponsored task is shared on.
 *
 * The value is what the admin console stores and what the app draws its icon
 * from; the label is what a human reads. `X` keeps the single-letter value the
 * rest of the codebase already uses for the network.
 */
enum SponsoredTaskType: string
{
    case Facebook = 'facebook';
    case Telegram = 'telegram';
    case Instagram = 'instagram';
    case TikTok = 'tiktok';
    case WhatsApp = 'whatsapp';
    case X = 'x';
    case YouTube = 'youtube';

    public function label(): string
    {
        return match ($this) {
            self::Facebook => 'Facebook',
            self::Telegram => 'Telegram',
            self::Instagram => 'Instagram',
            self::TikTok => 'TikTok',
            self::WhatsApp => 'WhatsApp',
            self::X => 'X (Twitter)',
            self::YouTube => 'YouTube',
        };
    }

    /** The sentence the task page uses to say where to post. */
    public function shareHint(): string
    {
        return match ($this) {
            self::Facebook => 'Post it on your Facebook timeline and in any group you belong to.',
            self::Telegram => 'Post it in a Telegram group or channel you are a member of.',
            self::Instagram => 'Share it to your Instagram feed or story.',
            self::TikTok => 'Post it as a TikTok video or photo with the message.',
            self::WhatsApp => 'Send it to your WhatsApp status and contacts.',
            self::X => 'Post it on your X timeline.',
            self::YouTube => 'Post it on your YouTube community tab.',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    public static function tryFromLabel(?string $value): self
    {
        return self::tryFrom(strtolower(trim((string) $value))) ?? self::Facebook;
    }
}
