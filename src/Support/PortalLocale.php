<?php

namespace MM\Aeris\Support;

use Carbon\CarbonInterface;
use MM\Aeris\Portal\Models\PortalSetting;

class PortalLocale
{
    public const OPTIONS = [
        'en_GB' => 'English (United Kingdom)',
        'en_US' => 'English (United States)',
    ];

    public static function configured(): ?string
    {
        return PortalSetting::query()->whereKey(1)->value('locale');
    }

    public static function languageTag(): string
    {
        return str_replace('_', '-', app()->getLocale());
    }

    public static function date(?CarbonInterface $date, string $defaultFormat, string $regionalFormat): ?string
    {
        $locale = app()->getLocale();

        return isset(self::OPTIONS[$locale])
            ? $date?->avoidMutation()->locale($locale)->isoFormat($regionalFormat)
            : $date?->format($defaultFormat);
    }
}
