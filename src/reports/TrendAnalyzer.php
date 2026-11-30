<?php

declare(strict_types=1);

namespace justinholtweb\telescope\reports;

use justinholtweb\telescope\helpers\Format;

/**
 * Compares two periods' per-page metrics and picks out what moved.
 *
 * Pure: takes the two maps {@see ReportBuilder::pageMetrics()} returns and
 * produces plain rows, so the thresholds can be tested without GA4.
 *
 * Each row has the shape
 * `{path, title, views, previousViews, change, changePercent, sessions, engagementRate}`,
 * where `changePercent` is null when the page had no views before (an increase
 * from zero has no meaningful percentage).
 */
final class TrendAnalyzer
{
    /**
     * @param array<string, PageMetrics> $current keyed by path
     * @param array<string, PageMetrics> $previous keyed by path
     */
    public function __construct(
        private readonly array $current,
        private readonly array $previous,
        private readonly TrendOptions $options = new TrendOptions(),
    ) {
    }

    /**
     * The most-viewed pages this period, with how they did last period.
     *
     * @return list<array<string, mixed>>
     */
    public function topPages(): array
    {
        $current = $this->current;
        uasort($current, static fn(PageMetrics $a, PageMetrics $b): int => $b->views <=> $a->views);

        return array_map(
            fn(string|int $path): array => $this->row((string)$path),
            array_slice(array_keys($current), 0, $this->options->limit),
        );
    }

    /**
     * Pages with the largest rise in views, by absolute change.
     *
     * Absolute rather than percentage: +400 views on a busy page matters more
     * than +300% on a quiet one, and the percentage is shown alongside.
     *
     * @return list<array<string, mixed>>
     */
    public function gainers(): array
    {
        $rows = array_filter($this->changes(), static fn(array $row): bool => $row['change'] > 0);
        usort($rows, static fn(array $a, array $b): int => $b['change'] <=> $a['change']);

        return array_slice($rows, 0, $this->options->limit);
    }

    /**
     * Pages with the largest fall in views, including pages that dropped to
     * nothing (which are absent from the current period entirely).
     *
     * @return list<array<string, mixed>>
     */
    public function decliners(): array
    {
        $rows = array_filter($this->changes(), static fn(array $row): bool => $row['change'] < 0);
        usort($rows, static fn(array $a, array $b): int => $a['change'] <=> $b['change']);

        return array_slice($rows, 0, $this->options->limit);
    }

    /**
     * Pages people reach but don't engage with: enough views to judge, and an
     * engagement rate under the threshold. Busiest first, since those cost the
     * most attention.
     *
     * @return list<array<string, mixed>>
     */
    public function lowEngagement(): array
    {
        $rows = [];

        foreach ($this->current as $path => $metrics) {
            if ($metrics->views < $this->options->minEngagementViews || $metrics->sessions === 0) {
                continue;
            }

            if ($metrics->engagementRate < $this->options->lowEngagementRate) {
                $rows[] = $this->row((string)$path);
            }
        }

        usort($rows, static fn(array $a, array $b): int => $b['views'] <=> $a['views']);

        return array_slice($rows, 0, $this->options->limit);
    }

    /**
     * Every path seen in either period, past the baseline floor.
     *
     * @return list<array<string, mixed>>
     */
    private function changes(): array
    {
        $rows = [];

        foreach (array_keys($this->current + $this->previous) as $path) {
            $views = $this->current[$path]->views ?? 0;
            $previousViews = $this->previous[$path]->views ?? 0;

            if (max($views, $previousViews) < $this->options->minBaselineViews) {
                continue;
            }

            $rows[] = $this->row((string)$path);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $path): array
    {
        $current = $this->current[$path] ?? PageMetrics::empty();
        $previous = $this->previous[$path] ?? PageMetrics::empty();

        return [
            'path' => $path,
            'title' => '',
            'views' => $current->views,
            'previousViews' => $previous->views,
            'change' => $current->views - $previous->views,
            'changePercent' => Format::change($current->views, $previous->views),
            'sessions' => $current->sessions,
            'engagementRate' => $current->engagementRate,
        ];
    }
}
