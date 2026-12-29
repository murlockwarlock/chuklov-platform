<?php

namespace App\Modules\Attribution\Application;

final class AttributionSourcePresentation
{
    private const array SourceLabels = [
        'friend' => 'По рекомендации знакомых',
        'referral' => 'По рекомендации знакомых',
        'social' => 'Социальные сети',
        'search' => 'Поиск в интернете',
        'partner' => 'Партнёр',
        'telegram_channel' => 'Telegram-канал',
        'website' => 'Сайт',
        'other' => 'Другое',
    ];

    private const array TechnicalLabels = [
        'telegram' => 'Telegram',
        'email_auth' => 'Email',
        'portal' => 'Портал',
        'site' => 'Сайт',
        'web' => 'Сайт',
        'website' => 'Сайт',
        'instagram' => 'Instagram',
        'facebook' => 'Социальные сети',
        'vk' => 'Социальные сети',
        'yandex' => 'Yandex',
        'google' => 'Google',
        'source' => 'Не указан',
        'manual' => 'Не указан',
        'legacy' => 'Не указан',
    ];

    private const array EnglishSourceLabels = [
        'friend' => 'Recommendation from someone I know',
        'referral' => 'Recommendation from someone I know',
        'social' => 'Social media',
        'search' => 'Internet search',
        'partner' => 'Partner',
        'telegram_channel' => 'Telegram channel',
        'website' => 'Website',
        'other' => 'Other',
    ];

    private const array EnglishTechnicalLabels = [
        'telegram' => 'Telegram',
        'email_auth' => 'Email',
        'portal' => 'Portal',
        'site' => 'Website',
        'web' => 'Website',
        'website' => 'Website',
        'instagram' => 'Instagram',
        'facebook' => 'Social media',
        'vk' => 'Social media',
        'yandex' => 'Yandex',
        'google' => 'Google',
        'source' => 'Not specified',
        'manual' => 'Not specified',
        'legacy' => 'Not specified',
    ];

    public static function label(?string $source, ?string $sourceType = null, string $locale = 'ru'): string
    {
        $value = trim((string) $source);
        $locale = strtolower($locale) === 'en' ? 'en' : 'ru';
        $sourceLabels = $locale === 'en' ? self::EnglishSourceLabels : self::SourceLabels;
        $technicalLabels = $locale === 'en' ? self::EnglishTechnicalLabels : self::TechnicalLabels;

        if ($value !== '') {
            $key = mb_strtolower($value);

            return $sourceLabels[$key] ?? $technicalLabels[$key] ?? $value;
        }

        return match (mb_strtolower(trim((string) $sourceType))) {
            'referral' => $locale === 'en' ? 'Referral link' : 'Реферальный переход',
            'utm' => $locale === 'en' ? 'UTM tags' : 'UTM-метки',
            default => $locale === 'en' ? 'Not specified' : 'Не указан',
        };
    }

    /** @return array<string, string> */
    public static function knownLabels(): array
    {
        return self::SourceLabels;
    }

    /** @return array<string, string> */
    public static function directSourceLabels(): array
    {
        return [
            ...self::SourceLabels,
            ...array_diff_key(self::TechnicalLabels, array_flip(['source', 'manual', 'legacy'])),
        ];
    }
}
