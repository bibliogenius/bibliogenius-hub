<?php

declare(strict_types=1);

namespace App\Service\Audience;

/**
 * One figure of an audience snapshot, in the long format shared by the
 * audience_snapshot table and the analyst's CSV: what was counted
 * (metric, unit), over which period, broken down along which dimension.
 * Aggregates only: no field ever holds an identifier.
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
        public readonly int $value,
        public readonly string $unit,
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

    public static function week(string $start, string $end, string $metric, int $value, string $unit): self
    {
        return new self(HubAudienceMeasurer::PLATFORM, $metric, '', self::TOTAL, self::GRANULARITY_WEEK, $start, $end, $value, $unit);
    }
}
