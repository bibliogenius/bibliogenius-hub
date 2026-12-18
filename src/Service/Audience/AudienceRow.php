<?php

declare(strict_types=1);

namespace App\Service\Audience;

/**
 * One figure of an audience snapshot, in the long format shared by the
 * audience_snapshot table and the analyst's CSV: what was counted
 * (metric, unit), over which period, broken down along which dimension.
 * Aggregates only: no field ever holds an identifier.
 *
 * Values are whole counts for the hub; store figures may carry a decimal
 * (a rate), at most 4 decimals as the NUMERIC(18, 4) column keeps, carried
 * as its validated dot-decimal string so nothing rounds it.
 */
final class AudienceRow
{
    public const GRANULARITY_INSTANT = 'instantane';
    public const GRANULARITY_WEEK = 'semaine';
    public const TOTAL = 'TOTAL';

    public function __construct(
        public readonly string $platform,
        public readonly string $metric,
        public readonly string $dimension,
        public readonly string $dimensionValue,
        public readonly string $granularity,
        public readonly string $periodStart,
        public readonly string $periodEnd,
        public readonly int|float|string $value,
        public readonly string $unit,
        /** Store figures: the report the value comes from. Empty for the hub. */
        public readonly string $sourceFile = '',
        /** Store figures: how the value was computed. Empty for the hub. */
        public readonly string $note = '',
    ) {}

    public static function instant(
        string $day,
        string $metric,
        int $value,
        string $unit,
        string $dimension = '',
        string $dimensionValue = self::TOTAL,
    ): self {
        return new self(HubAudienceMeasurer::PLATFORM, $metric, $dimension, $dimensionValue, self::GRANULARITY_INSTANT, $day, $day, $value, $unit);
    }

    /**
     * NUMERIC comes back as "546.0000": plain integers for whole values,
     * otherwise a dot decimal without trailing zeros, never a comma.
     */
    public static function formatNumber(string $value): string
    {
        if (!str_contains($value, '.')) {
            return $value;
        }
        $trimmed = rtrim(rtrim($value, '0'), '.');

        return $trimmed === '' || $trimmed === '-' ? '0' : $trimmed;
    }

    public static function week(string $start, string $end, string $metric, int $value, string $unit): self
    {
        return new self(HubAudienceMeasurer::PLATFORM, $metric, '', self::TOTAL, self::GRANULARITY_WEEK, $start, $end, $value, $unit);
    }
}
