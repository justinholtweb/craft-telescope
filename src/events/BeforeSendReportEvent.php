<?php

declare(strict_types=1);

namespace justinholtweb\telescope\events;

use craft\events\CancelableEvent;
use craft\models\Site;
use justinholtweb\telescope\reports\ComparisonReport;

/**
 * Fired before a scheduled report is emailed. Handlers may change the
 * recipients or subject, or set `isValid` to false to stop the send.
 */
class BeforeSendReportEvent extends CancelableEvent
{
    public Site $site;

    public ComparisonReport $report;

    /** @var list<string> */
    public array $recipients = [];

    public string $subject = '';
}
