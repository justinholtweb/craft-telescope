<?php

declare(strict_types=1);

namespace justinholtweb\telescope\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\View;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use justinholtweb\telescope\errors\TelescopeException;
use justinholtweb\telescope\events\BeforeSendReportEvent;
use justinholtweb\telescope\events\DefineReportSectionsEvent;
use justinholtweb\telescope\events\RenderReportPdfEvent;
use justinholtweb\telescope\ga4\Period;
use justinholtweb\telescope\helpers\Chart;
use justinholtweb\telescope\migrations\m261130_000000_create_reports_table;
use justinholtweb\telescope\models\Settings;
use justinholtweb\telescope\Plugin;
use justinholtweb\telescope\reports\ComparisonReport;
use justinholtweb\telescope\reports\ReportTable;

/**
 * Scheduled weekly and monthly comparison reports: build, archive, email.
 *
 * Craft glue only. The numbers come from {@see \justinholtweb\telescope\reports\ReportBuilder::buildComparison()};
 * this class decides the periods, lets the host site add tables, keeps the
 * archive, and hands the PDF to whoever can render one.
 */
class Reports extends Component
{
    /**
     * @event DefineReportSectionsEvent Add host-specific tables to a report.
     */
    public const EVENT_DEFINE_SECTIONS = 'defineSections';

    /**
     * @event RenderReportPdfEvent Turn a report's HTML into a PDF.
     */
    public const EVENT_RENDER_PDF = 'renderPdf';

    /**
     * @event BeforeSendReportEvent Change recipients or subject, or cancel.
     */
    public const EVENT_BEFORE_SEND = 'beforeSend';

    public const TABLE = m261130_000000_create_reports_table::TABLE;

    /**
     * The period a report sent at `$now` covers, and the one it is compared
     * with: last week against the week before, last month against the month
     * before.
     *
     * @return array{0: Period, 1: Period}
     */
    public static function periodsFor(string $frequency, DateTimeImmutable $now): array
    {
        $current = match ($frequency) {
            ComparisonReport::WEEKLY => Period::previousWeek($now),
            ComparisonReport::MONTHLY => Period::previousMonth($now),
            default => throw new InvalidArgumentException("Unknown report frequency: {$frequency}"),
        };

        return [$current, $current->precedingPeriod()];
    }

    /**
     * Build — but do not archive or send — the report for a site.
     */
    public function build(Site $site, string $frequency, ?DateTimeImmutable $now = null): ComparisonReport
    {
        [$period, $previous] = self::periodsFor($frequency, $now ?? $this->now());
        $analytics = Plugin::getInstance()->getAnalytics();
        $builder = $analytics->createBuilder($site);

        if ($builder === null) {
            return $this->emptyReport($frequency, $period, $previous)
                ->withErrors(['Telescope is not configured for this site.']);
        }

        $errors = [];
        $pages = [];
        $previousPages = [];

        try {
            $pages = $analytics->getPageMetrics($site->id, $period);
            $previousPages = $analytics->getPageMetrics($site->id, $previous);
        } catch (TelescopeException $e) {
            Craft::error("Telescope page breakdown failed: {$e->getMessage()}", __METHOD__);
            $errors[] = "Page breakdown: {$e->getMessage()}";
        }

        $report = $builder->buildComparison(
            $frequency,
            $period,
            $previous,
            $pages,
            $previousPages,
            $this->settings()->getTrendOptions(),
        )->withErrors($errors);

        try {
            $report = $report->withTitles($builder->titlesForPaths($report->paths(), $period));
        } catch (TelescopeException $e) {
            // Paths stand in for titles; not worth failing the report over.
            Craft::warning("Telescope title lookup failed: {$e->getMessage()}", __METHOD__);
        }

        if ($this->hasEventHandlers(self::EVENT_DEFINE_SECTIONS)) {
            $event = new DefineReportSectionsEvent([
                'site' => $site,
                'frequency' => $frequency,
                'period' => $period,
                'previousPeriod' => $previous,
                'pages' => $pages,
                'previousPages' => $previousPages,
                'report' => $report,
            ]);

            $this->trigger(self::EVENT_DEFINE_SECTIONS, $event);

            // A handler is third-party code: drop anything that is not a table
            // rather than letting it fail the whole report at render time.
            $report = $report->withTables(array_values(array_filter(
                $event->tables,
                // @phpstan-ignore instanceof.alwaysTrue
                static fn($table): bool => $table instanceof ReportTable,
            )));
        }

        return $report;
    }

    /**
     * Build, archive and email one site's report, unless it has already gone.
     *
     * @param list<string>|null $to send here instead of the configured
     *                              recipients; the archive is not marked sent
     * @return string what happened, for the console
     */
    public function run(
        Site $site,
        string $frequency,
        ?DateTimeImmutable $now = null,
        ?array $to = null,
        bool $dryRun = false,
        bool $force = false,
    ): string {
        [$period] = self::periodsFor($frequency, $now ?? $this->now());
        $existing = $this->findForPeriod($site->id, $frequency, $period->startDate);

        if ($existing !== null && $existing['sentAt'] !== null && !$force && $to === null) {
            return "{$site->handle} {$frequency} {$period->label}: already sent on {$existing['sentAt']}.";
        }

        $report = $this->build($site, $frequency, $now);

        if ($dryRun) {
            return "{$site->handle} {$frequency} {$period->label}: built (dry run) — "
                . count($report->topPages) . ' top pages, ' . count($report->tables) . ' extra tables'
                . ($report->hasErrors() ? ', errors: ' . rtrim(implode('; ', $report->errors), '.') : '') . '.';
        }

        if (!$report->hasData() && $report->hasErrors()) {
            Craft::error("Telescope {$frequency} report for {$site->handle} not sent: " . implode('; ', $report->errors), __METHOD__);

            return "{$site->handle} {$frequency}: not sent — " . implode('; ', $report->errors);
        }

        $id = $this->archive($site, $report);
        $recipients = $to ?? $this->settings()->getReportRecipients($site->handle);

        if ($recipients === []) {
            return "{$site->handle} {$frequency} {$period->label}: archived as #{$id}; no recipients configured.";
        }

        $sent = $this->send($site, $report, $recipients, $id);

        if ($sent && $to === null) {
            Db::update(self::TABLE, [
                'sentAt' => Db::prepareDateForDb(new DateTimeImmutable()),
                'recipients' => implode(', ', $recipients),
            ], ['id' => $id]);
        }

        return "{$site->handle} {$frequency} {$period->label}: "
            . ($sent ? 'sent to ' . implode(', ', $recipients) : 'send failed or was cancelled')
            . " (archive #{$id}).";
    }

    /**
     * Store a report, replacing any earlier copy for the same period.
     */
    public function archive(Site $site, ComparisonReport $report): int
    {
        // The column is JSON, so the array goes in as-is: Yii encodes it, and
        // a pre-encoded string would be stored as a JSON *string*.
        $data = $report->toArray();

        Db::upsert(self::TABLE, [
            'siteId' => $site->id,
            'frequency' => $report->frequency,
            'periodStart' => $report->periodStart,
            'periodEnd' => $report->periodEnd,
            'data' => $data,
        ], [
            'data' => $data,
            'periodEnd' => $report->periodEnd,
        ]);

        return (int)$this->query()
            ->select(['id'])
            ->where(['siteId' => $site->id, 'frequency' => $report->frequency, 'periodStart' => $report->periodStart])
            ->scalar();
    }

    /**
     * @return array{id: int, siteId: int, frequency: string, periodStart: string, sentAt: string|null, recipients: string|null, dateCreated: string, report: ComparisonReport}|null
     */
    public function find(int $id): ?array
    {
        $row = $this->query()->where(['id' => $id])->one();

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * @return array{id: int, siteId: int, frequency: string, periodStart: string, sentAt: string|null, recipients: string|null, dateCreated: string, report: ComparisonReport}|null
     */
    public function findForPeriod(int $siteId, string $frequency, string $periodStart): ?array
    {
        $row = $this->query()
            ->where(['siteId' => $siteId, 'frequency' => $frequency, 'periodStart' => $periodStart])
            ->one();

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * The archive, newest first, without the report bodies.
     *
     * @param list<int>|null $siteIds
     * @return list<array<string, mixed>>
     */
    public function findAll(?array $siteIds = null, int $limit = 100): array
    {
        $query = $this->query()
            ->select(['id', 'siteId', 'frequency', 'periodStart', 'periodEnd', 'sentAt', 'recipients', 'dateCreated'])
            ->orderBy(['periodStart' => SORT_DESC, 'frequency' => SORT_ASC])
            ->limit($limit);

        if ($siteIds !== null) {
            $query->andWhere(['siteId' => $siteIds]);
        }

        return array_values($query->all());
    }

    /**
     * Delete archived reports older than the configured retention.
     */
    public function prune(): int
    {
        $days = $this->settings()->getReportArchiveDays();

        if ($days === 0) {
            return 0;
        }

        $cutoff = (new DateTimeImmutable())->modify("-{$days} days")->format('Y-m-d');

        return Db::delete(self::TABLE, ['<', 'periodEnd', $cutoff]);
    }

    /**
     * Email a report, with a PDF if a handler can render one.
     *
     * @param list<string> $recipients
     */
    public function send(Site $site, ComparisonReport $report, array $recipients, ?int $archiveId = null): bool
    {
        $event = new BeforeSendReportEvent([
            'site' => $site,
            'report' => $report,
            'recipients' => $recipients,
            'subject' => $this->subject($site, $report),
        ]);

        $this->trigger(self::EVENT_BEFORE_SEND, $event);

        if (!$event->isValid || $event->recipients === []) {
            return false;
        }

        $message = Craft::$app->getMailer()->compose()
            ->setTo($event->recipients)
            ->setSubject($event->subject)
            ->setHtmlBody($this->renderEmail($site, $report, $archiveId));

        $pdf = $this->renderPdf($site, $report);

        if ($pdf !== null) {
            $message->attachContent($pdf, [
                'fileName' => $this->filename($site, $report),
                'contentType' => 'application/pdf',
            ]);
        }

        try {
            return $message->send();
        } catch (\Throwable $e) {
            Craft::error("Telescope report email failed: {$e->getMessage()}", __METHOD__);

            return false;
        }
    }

    public function renderEmail(Site $site, ComparisonReport $report, ?int $archiveId = null): string
    {
        return $this->renderTemplate('telescope/report/email', [
            'report' => $report,
            'site' => $site,
            'reportUrl' => $archiveId !== null ? UrlHelper::cpUrl("telescope/archive/{$archiveId}") : null,
        ]);
    }

    /**
     * The standalone document a PDF is made from.
     */
    public function renderPdfHtml(Site $site, ComparisonReport $report): string
    {
        return $this->renderTemplate('telescope/report/pdf', [
            'report' => $report,
            'site' => $site,
            'chart' => $this->chartDataUri($report),
            'generatedAt' => $this->now(),
        ]);
    }

    /**
     * The report as a PDF, or null when no handler renders one.
     */
    public function renderPdf(Site $site, ComparisonReport $report): ?string
    {
        if (!$this->hasEventHandlers(self::EVENT_RENDER_PDF)) {
            Craft::info('No Telescope PDF renderer is registered; reports go out without an attachment.', __METHOD__);

            return null;
        }

        $event = new RenderReportPdfEvent([
            'site' => $site,
            'report' => $report,
            'html' => $this->renderPdfHtml($site, $report),
            'filename' => $this->filename($site, $report),
        ]);

        try {
            $this->trigger(self::EVENT_RENDER_PDF, $event);
        } catch (\Throwable $e) {
            Craft::error("Telescope PDF rendering failed: {$e->getMessage()}", __METHOD__);

            return null;
        }

        return $event->pdf !== null && $event->pdf !== '' ? $event->pdf : null;
    }

    public function filename(Site $site, ComparisonReport $report): string
    {
        return "{$site->handle}-{$report->frequency}-analytics-{$report->periodStart}.pdf";
    }

    public function subject(Site $site, ComparisonReport $report): string
    {
        $frequency = $report->frequency === ComparisonReport::MONTHLY ? 'Monthly' : 'Weekly';

        return "{$frequency} analytics: {$site->name}, {$report->periodLabel}";
    }

    /**
     * The timeline as an SVG data URI: this period against the last, laid
     * over each other day by day. A data URI because the PDF and the email
     * are both standalone documents with no stylesheet.
     */
    public function chartDataUri(ComparisonReport $report): ?string
    {
        if ($report->timeline === []) {
            return null;
        }

        $series = [[
            'label' => $report->periodLabel,
            'color' => '#2563eb',
            'values' => array_map(static fn(array $day): int => $day['views'], $report->timeline),
        ]];

        if ($report->previousTimeline !== []) {
            $series[] = [
                'label' => $report->previousLabel,
                'color' => '#94a3b8',
                'values' => array_map(static fn(array $day): int => $day['views'], $report->previousTimeline),
            ];
        }

        // "Nov 23" rather than the ISO date: shorter, so the last label fits.
        $labels = array_map(
            static fn(array $day): string => ($date = DateTimeImmutable::createFromFormat('!Y-m-d', $day['date'])) !== false
                ? $date->format('M j')
                : $day['date'],
            $report->timeline,
        );
        $svg = Chart::line($series, $labels, 960, 260);

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(Craft::$app->getTimeZone()));
    }

    private function emptyReport(string $frequency, Period $period, Period $previous): ComparisonReport
    {
        return new ComparisonReport($frequency, $period->startDate, $period->endDate, $period->label, $previous->label);
    }

    /**
     * Render a plugin template whatever mode the request is in — the cron
     * runs from the console, the archive screen from the CP.
     *
     * @param array<string, mixed> $variables
     */
    private function renderTemplate(string $template, array $variables): string
    {
        return Craft::$app->getView()->renderTemplate($template, $variables, View::TEMPLATE_MODE_CP);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, siteId: int, frequency: string, periodStart: string, sentAt: string|null, recipients: string|null, dateCreated: string, report: ComparisonReport}
     */
    private function hydrate(array $row): array
    {
        $data = is_string($row['data']) ? Json::decodeIfJson($row['data']) : $row['data'];

        return [
            'id' => (int)$row['id'],
            'siteId' => (int)$row['siteId'],
            'frequency' => (string)$row['frequency'],
            'periodStart' => (string)$row['periodStart'],
            'sentAt' => $row['sentAt'] !== null ? (string)$row['sentAt'] : null,
            'recipients' => $row['recipients'] !== null ? (string)$row['recipients'] : null,
            'dateCreated' => (string)$row['dateCreated'],
            'report' => ComparisonReport::fromArray(is_array($data) ? $data : []),
        ];
    }

    private function query(): Query
    {
        return (new Query())->from(self::TABLE);
    }

    private function settings(): Settings
    {
        return Plugin::getInstance()->getSettings();
    }
}
