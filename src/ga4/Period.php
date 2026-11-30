<?php

declare(strict_types=1);

namespace justinholtweb\telescope\ga4;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A date range for a GA4 report.
 *
 * GA4's Data API accepts three flavours of date string — `NdaysAgo`, the
 * keywords `today`/`yesterday`, and absolute `YYYY-MM-DD` dates — so this class
 * validates and carries them rather than converting everything to absolute
 * dates (which would make the cache key change every day for no reason).
 */
final class Period
{
    /**
     * The earliest date the GA4 Data API accepts.
     *
     * @see https://developers.google.com/analytics/devguides/reporting/data/v1/rest/v1beta/DateRange
     */
    public const EARLIEST_DATE = '2015-08-14';

    /**
     * Preset periods offered in the control panel, keyed by handle.
     *
     * @var array<string, array{label: string, startDate: string, endDate: string}>
     */
    private const PRESETS = [
        'last7days' => ['label' => 'Last 7 days', 'startDate' => '7daysAgo', 'endDate' => 'today'],
        'last14days' => ['label' => 'Last 14 days', 'startDate' => '14daysAgo', 'endDate' => 'today'],
        'last28days' => ['label' => 'Last 28 days', 'startDate' => '28daysAgo', 'endDate' => 'today'],
        'last30days' => ['label' => 'Last 30 days', 'startDate' => '30daysAgo', 'endDate' => 'today'],
        'last90days' => ['label' => 'Last 90 days', 'startDate' => '90daysAgo', 'endDate' => 'today'],
        'last365days' => ['label' => 'Last 365 days', 'startDate' => '365daysAgo', 'endDate' => 'today'],
        'allTime' => ['label' => 'All time', 'startDate' => self::EARLIEST_DATE, 'endDate' => 'today'],
    ];

    private function __construct(
        public readonly string $startDate,
        public readonly string $endDate,
        public readonly string $label,
        public readonly ?string $handle = null,
    ) {
    }

    /**
     * Build a period from two GA4 date strings.
     *
     * @throws InvalidArgumentException if either date is not a valid GA4 date expression
     */
    public static function create(string $startDate, string $endDate = 'today', ?string $label = null): self
    {
        self::assertValidDate($startDate, 'start');
        self::assertValidDate($endDate, 'end');

        return new self($startDate, $endDate, $label ?? "{$startDate} – {$endDate}");
    }

    /**
     * The Monday-to-Sunday week before the one containing `$now`.
     *
     * Scheduled reports cover closed calendar periods rather than rolling
     * windows: a weekly report sent on Monday describes last week, and running
     * it twice gives the same numbers. The clock is injected so the boundaries
     * are testable; `$now` should already be in the site's timezone.
     */
    public static function previousWeek(DateTimeImmutable $now): self
    {
        $thisMonday = $now->setTime(0, 0)->modify('monday this week');

        return self::between($thisMonday->modify('-7 days'), $thisMonday->modify('-1 day'));
    }

    /**
     * The calendar month before the one containing `$now`.
     */
    public static function previousMonth(DateTimeImmutable $now): self
    {
        $start = $now->setTime(0, 0)->modify('first day of last month');

        return self::between($start, $start->modify('last day of this month'));
    }

    /**
     * A closed range between two dates, labelled for people.
     */
    public static function between(DateTimeImmutable $start, DateTimeImmutable $end): self
    {
        if ($end < $start) {
            throw new InvalidArgumentException('A period cannot end before it starts.');
        }

        return self::create($start->format('Y-m-d'), $end->format('Y-m-d'), self::rangeLabel($start, $end));
    }

    /**
     * The period of the same shape immediately before this one — what a
     * week-over-week or month-over-month comparison measures against.
     *
     * A whole calendar month is followed back to the whole previous month (so
     * March compares with February, not with the 31 days before it); any other
     * range is shifted back by its own length.
     *
     * @throws InvalidArgumentException for relative ranges (`7daysAgo`), which
     *                                  have no fixed length to step back by
     */
    public function precedingPeriod(): self
    {
        $start = $this->absoluteDate($this->startDate);
        $end = $this->absoluteDate($this->endDate);

        if ($start->format('j') === '1' && $end->format('Y-m-d') === $start->modify('last day of this month')->format('Y-m-d')) {
            $previousStart = $start->modify('first day of last month');

            return self::between($previousStart, $previousStart->modify('last day of this month'));
        }

        $days = (int)$start->diff($end)->days + 1;

        return self::between($start->modify("-{$days} days"), $end->modify("-{$days} days"));
    }

    /**
     * Number of days the period covers, inclusive. Only meaningful for
     * absolute ranges.
     */
    public function days(): int
    {
        return (int)$this->absoluteDate($this->startDate)->diff($this->absoluteDate($this->endDate))->days + 1;
    }

    /**
     * "Nov 16 – 22, 2026", "Oct 26 – Nov 1, 2026", "Dec 28, 2026 – Jan 3, 2027",
     * or "November 2026" for a whole calendar month.
     */
    public static function rangeLabel(DateTimeImmutable $start, DateTimeImmutable $end): string
    {
        if ($start->format('j') === '1' && $end->format('Y-m-d') === $start->modify('last day of this month')->format('Y-m-d')) {
            return $start->format('F Y');
        }

        if ($start->format('Y') !== $end->format('Y')) {
            return $start->format('M j, Y') . ' – ' . $end->format('M j, Y');
        }

        if ($start->format('m') !== $end->format('m')) {
            return $start->format('M j') . ' – ' . $end->format('M j, Y');
        }

        if ($start->format('j') === $end->format('j')) {
            return $start->format('M j, Y');
        }

        return $start->format('M j') . ' – ' . $end->format('j, Y');
    }

    /**
     * Build a period from a preset handle, e.g. `last28days`.
     *
     * @throws InvalidArgumentException if the handle is not a known preset
     */
    public static function preset(string $handle): self
    {
        if (!isset(self::PRESETS[$handle])) {
            throw new InvalidArgumentException("Unknown period preset: {$handle}");
        }

        $preset = self::PRESETS[$handle];

        return new self($preset['startDate'], $preset['endDate'], $preset['label'], $handle);
    }

    /**
     * The period used when nothing else resolves.
     */
    public const DEFAULT_PRESET = 'last28days';

    /**
     * Resolve a value that may be a preset handle or a raw GA4 start date.
     *
     * Both the value and the fallback are treated as untrusted — either can
     * come from settings a site owner typed by hand — so an unusable value
     * degrades to the default period rather than throwing mid-render.
     */
    public static function resolve(?string $value, ?string $fallback = null): self
    {
        foreach ([$value, $fallback] as $candidate) {
            $candidate = $candidate !== null ? trim($candidate) : '';

            if ($candidate === '') {
                continue;
            }

            if (isset(self::PRESETS[$candidate])) {
                return self::preset($candidate);
            }

            try {
                return self::create($candidate);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return self::preset(self::DEFAULT_PRESET);
    }

    /**
     * All preset handles mapped to their human labels, for CP dropdowns.
     *
     * @return array<string, string>
     */
    public static function presetOptions(): array
    {
        return array_map(static fn(array $preset): string => $preset['label'], self::PRESETS);
    }

    public static function isValidDate(string $date): bool
    {
        if ($date === 'today' || $date === 'yesterday') {
            return true;
        }

        if (preg_match('/^(\d+)daysAgo$/', $date) === 1) {
            return true;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches) === 1) {
            return checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1]);
        }

        return false;
    }

    /**
     * The date range in the shape the Data API expects.
     *
     * @return array{startDate: string, endDate: string}
     */
    public function toArray(): array
    {
        return [
            'startDate' => $this->startDate,
            'endDate' => $this->endDate,
        ];
    }

    /**
     * A stable, filesystem/cache-safe identifier for this range.
     */
    public function cacheKey(): string
    {
        return $this->handle ?? "{$this->startDate}_{$this->endDate}";
    }

    private function absoluteDate(string $date): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new InvalidArgumentException("Period {$this->label} is relative ({$date}); only absolute ranges have a preceding period.");
        }

        return new DateTimeImmutable($date);
    }

    private static function assertValidDate(string $date, string $which): void
    {
        if (!self::isValidDate($date)) {
            throw new InvalidArgumentException("Invalid GA4 {$which} date: {$date}");
        }
    }
}
