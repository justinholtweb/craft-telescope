<?php

declare(strict_types=1);

namespace justinholtweb\telescope\events;

use craft\models\Site;
use justinholtweb\telescope\ga4\Period;
use justinholtweb\telescope\reports\ComparisonReport;
use justinholtweb\telescope\reports\PageMetrics;
use justinholtweb\telescope\reports\ReportTable;
use yii\base\Event;

/**
 * Lets a host site add its own tables to a scheduled report.
 *
 * Telescope has already fetched every page's metrics for both periods; they
 * are here so a handler can join them to its own content (by path, see
 * `PathHelper::pathFromUrl()`) without making GA4 calls of its own.
 */
class DefineReportSectionsEvent extends Event
{
    public Site $site;

    public string $frequency;

    public Period $period;

    public Period $previousPeriod;

    /** @var array<string, PageMetrics> keyed by normalised path */
    public array $pages = [];

    /** @var array<string, PageMetrics> keyed by normalised path */
    public array $previousPages = [];

    /** The report so far, for reference. */
    public ComparisonReport $report;

    /** @var list<ReportTable> append to add sections */
    public array $tables = [];
}
