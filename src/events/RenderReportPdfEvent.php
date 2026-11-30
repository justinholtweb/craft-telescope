<?php

declare(strict_types=1);

namespace justinholtweb\telescope\events;

use craft\models\Site;
use justinholtweb\telescope\reports\ComparisonReport;
use yii\base\Event;

/**
 * Asks the host site to turn a report into a PDF.
 *
 * Telescope has no PHP dependencies, so it cannot render a PDF itself. It
 * renders `html` — a self-contained, table-based document with inline styles,
 * written to suit mPDF and Dompdf — and a handler sets `pdf` to the bytes.
 * With no handler, reports are emailed without an attachment.
 */
class RenderReportPdfEvent extends Event
{
    public Site $site;

    public ComparisonReport $report;

    public string $html = '';

    /** Set by a handler: the rendered PDF. */
    public ?string $pdf = null;

    public string $filename = 'report.pdf';
}
