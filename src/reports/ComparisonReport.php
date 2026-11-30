<?php

declare(strict_types=1);

namespace justinholtweb\telescope\reports;

use justinholtweb\telescope\helpers\Format;

/**
 * One period measured against the one before it: the scheduled weekly and
 * monthly reports.
 *
 * Array-serialisable like {@see SiteReport}, because a report is archived as
 * JSON when it is sent and re-rendered from the archive afterwards — the
 * numbers in an old report must not change when GA4 reprocesses data.
 */
final class ComparisonReport
{
    public const WEEKLY = 'weekly';
    public const MONTHLY = 'monthly';
    public const FREQUENCIES = [self::WEEKLY, self::MONTHLY];

    /**
     * @param list<array{date: string, views: int, users: int}> $timeline
     * @param list<array{date: string, views: int, users: int}> $previousTimeline
     * @param list<array<string, mixed>> $topPages
     * @param list<array<string, mixed>> $gainers
     * @param list<array<string, mixed>> $decliners
     * @param list<array<string, mixed>> $lowEngagement
     * @param list<ReportTable> $tables extra sections added by the host site
     * @param list<string> $errors
     */
    public function __construct(
        public readonly string $frequency,
        public readonly string $periodStart,
        public readonly string $periodEnd,
        public readonly string $periodLabel,
        public readonly string $previousLabel,
        public readonly PageMetrics $totals = new PageMetrics(),
        public readonly PageMetrics $previousTotals = new PageMetrics(),
        public readonly array $timeline = [],
        public readonly array $previousTimeline = [],
        public readonly array $topPages = [],
        public readonly array $gainers = [],
        public readonly array $decliners = [],
        public readonly array $lowEngagement = [],
        public readonly array $tables = [],
        public readonly array $errors = [],
    ) {
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    public function hasData(): bool
    {
        return $this->totals->hasData() || $this->previousTotals->hasData();
    }

    /**
     * A copy with the host's tables appended.
     *
     * @param list<ReportTable> $tables
     */
    public function withTables(array $tables): self
    {
        return $this->copy(tables: [...$this->tables, ...$tables]);
    }

    /**
     * A copy with display titles filled in for the page rows.
     *
     * @param array<string, string> $titles path => title
     */
    public function withTitles(array $titles): self
    {
        $apply = static fn(array $rows): array => array_map(
            static fn(array $row): array => ['title' => $titles[$row['path'] ?? ''] ?? ($row['title'] ?? '')] + $row,
            $rows,
        );

        return $this->copy(
            topPages: $apply($this->topPages),
            gainers: $apply($this->gainers),
            decliners: $apply($this->decliners),
            lowEngagement: $apply($this->lowEngagement),
        );
    }

    /**
     * @param list<string> $errors
     */
    public function withErrors(array $errors): self
    {
        return $this->copy(errors: [...$this->errors, ...$errors]);
    }

    /**
     * Every path a report row points at, for title lookup.
     *
     * @return list<string>
     */
    public function paths(): array
    {
        $paths = [];

        foreach ([$this->topPages, $this->gainers, $this->decliners, $this->lowEngagement] as $rows) {
            foreach ($rows as $row) {
                $paths[] = (string)($row['path'] ?? '');
            }
        }

        return array_values(array_unique(array_filter($paths, static fn(string $p): bool => $p !== '')));
    }

    /**
     * The headline tiles, each with last period's value and the change.
     *
     * `good` says whether the movement is welcome — up is good for views, down
     * is good for bounce rate — so templates colour it without knowing which
     * metric is which. It is null when nothing changed or there is no baseline.
     *
     * @return list<array{key: string, label: string, value: string, previous: string, change: float|null, good: bool|null}>
     */
    public function cards(): array
    {
        $now = $this->totals;
        $before = $this->previousTotals;

        $card = static function(string $key, string $label, float $current, float $previous, string $value, string $previousValue, bool $higherIsBetter = true): array {
            $change = Format::change($current, $previous);

            return [
                'key' => $key,
                'label' => $label,
                'value' => $value,
                'previous' => $previousValue,
                'change' => $change,
                'good' => $change === null || abs($change) < 0.05 ? null : (($change > 0) === $higherIsBetter),
            ];
        };

        return [
            $card('views', 'Page views', $now->views, $before->views, Format::number($now->views), Format::number($before->views)),
            $card('users', 'Visitors', $now->users, $before->users, Format::number($now->users), Format::number($before->users)),
            $card('newUsers', 'New visitors', $now->newUsers, $before->newUsers, Format::number($now->newUsers), Format::number($before->newUsers)),
            $card('sessions', 'Sessions', $now->sessions, $before->sessions, Format::number($now->sessions), Format::number($before->sessions)),
            $card('engagement', 'Engagement rate', $now->engagementRate, $before->engagementRate, Format::percent($now->engagementRate), Format::percent($before->engagementRate)),
            $card('duration', 'Avg. session', $now->averageSessionDuration, $before->averageSessionDuration, Format::duration($now->averageSessionDuration), Format::duration($before->averageSessionDuration)),
            $card('bounce', 'Bounce rate', $now->bounceRate, $before->bounceRate, Format::percent($now->bounceRate), Format::percent($before->bounceRate), false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'frequency' => $this->frequency,
            'periodStart' => $this->periodStart,
            'periodEnd' => $this->periodEnd,
            'periodLabel' => $this->periodLabel,
            'previousLabel' => $this->previousLabel,
            'totals' => $this->totals->toArray(),
            'previousTotals' => $this->previousTotals->toArray(),
            'timeline' => $this->timeline,
            'previousTimeline' => $this->previousTimeline,
            'topPages' => $this->topPages,
            'gainers' => $this->gainers,
            'decliners' => $this->decliners,
            'lowEngagement' => $this->lowEngagement,
            'tables' => array_map(static fn(ReportTable $table): array => $table->toArray(), $this->tables),
            'errors' => $this->errors,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            frequency: (string)($data['frequency'] ?? self::WEEKLY),
            periodStart: (string)($data['periodStart'] ?? ''),
            periodEnd: (string)($data['periodEnd'] ?? ''),
            periodLabel: (string)($data['periodLabel'] ?? ''),
            previousLabel: (string)($data['previousLabel'] ?? ''),
            totals: PageMetrics::fromArray(is_array($data['totals'] ?? null) ? $data['totals'] : []),
            previousTotals: PageMetrics::fromArray(is_array($data['previousTotals'] ?? null) ? $data['previousTotals'] : []),
            timeline: self::rows($data, 'timeline'),
            previousTimeline: self::rows($data, 'previousTimeline'),
            topPages: self::rows($data, 'topPages'),
            gainers: self::rows($data, 'gainers'),
            decliners: self::rows($data, 'decliners'),
            lowEngagement: self::rows($data, 'lowEngagement'),
            tables: array_map(static fn(array $table): ReportTable => ReportTable::fromArray($table), self::rows($data, 'tables')),
            errors: array_values(array_map(strval(...), is_array($data['errors'] ?? null) ? $data['errors'] : [])),
        );
    }

    /**
     * @param list<array<string, mixed>>|null $topPages
     * @param list<array<string, mixed>>|null $gainers
     * @param list<array<string, mixed>>|null $decliners
     * @param list<array<string, mixed>>|null $lowEngagement
     * @param list<ReportTable>|null $tables
     * @param list<string>|null $errors
     */
    private function copy(
        ?array $topPages = null,
        ?array $gainers = null,
        ?array $decliners = null,
        ?array $lowEngagement = null,
        ?array $tables = null,
        ?array $errors = null,
    ): self {
        return new self(
            frequency: $this->frequency,
            periodStart: $this->periodStart,
            periodEnd: $this->periodEnd,
            periodLabel: $this->periodLabel,
            previousLabel: $this->previousLabel,
            totals: $this->totals,
            previousTotals: $this->previousTotals,
            timeline: $this->timeline,
            previousTimeline: $this->previousTimeline,
            topPages: $topPages ?? $this->topPages,
            gainers: $gainers ?? $this->gainers,
            decliners: $decliners ?? $this->decliners,
            lowEngagement: $lowEngagement ?? $this->lowEngagement,
            tables: $tables ?? $this->tables,
            errors: $errors ?? $this->errors,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private static function rows(array $data, string $key): array
    {
        $rows = $data[$key] ?? [];

        if (!is_array($rows)) {
            return [];
        }

        return array_values(array_filter($rows, 'is_array'));
    }
}
