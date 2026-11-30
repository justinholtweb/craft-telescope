<?php

declare(strict_types=1);

namespace justinholtweb\telescope\reports;

/**
 * Thresholds that decide what a comparison report calls "trending" or
 * "underperforming".
 *
 * Every list is noise without a floor: a page going from 1 view to 3 is a 200%
 * rise and means nothing. The defaults suit a site with a few thousand views a
 * week; a much smaller site will want lower floors.
 */
final class TrendOptions
{
    public function __construct(
        /** A page needs at least this many views in one of the two periods to count as gaining or declining. */
        public readonly int $minBaselineViews = 20,
        /** A page needs at least this many views before its engagement rate is judged. */
        public readonly int $minEngagementViews = 50,
        /** Pages engaging fewer sessions than this (0–1) are listed as low engagement. */
        public readonly float $lowEngagementRate = 0.35,
        /** Rows in each list. */
        public readonly int $limit = 10,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        return new self(
            minBaselineViews: max(0, (int)($config['minBaselineViews'] ?? 20)),
            minEngagementViews: max(0, (int)($config['minEngagementViews'] ?? 50)),
            lowEngagementRate: min(1.0, max(0.0, (float)($config['lowEngagementRate'] ?? 0.35))),
            limit: min(100, max(1, (int)($config['limit'] ?? 10))),
        );
    }
}
