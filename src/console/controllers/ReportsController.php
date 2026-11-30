<?php

declare(strict_types=1);

namespace justinholtweb\telescope\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use craft\models\Site;
use DateTimeImmutable;
use DateTimeZone;
use justinholtweb\telescope\models\Settings;
use justinholtweb\telescope\Plugin;
use justinholtweb\telescope\reports\ComparisonReport;
use justinholtweb\telescope\services\Reports;
use yii\console\ExitCode;

/**
 * Scheduled weekly and monthly comparison reports.
 *
 * Schedule `send` once a week and once a month — each run reports on the last
 * whole week or month, and a second run for the same period does nothing:
 *
 *     0 7 * * 1  php craft telescope/reports/send --frequency=weekly
 *     0 7 1 * *  php craft telescope/reports/send --frequency=monthly
 */
class ReportsController extends Controller
{
    /**
     * `weekly` or `monthly`.
     */
    public string $frequency = ComparisonReport::WEEKLY;

    /**
     * Limit to one site handle. Defaults to every site in the `reportSites` setting.
     */
    public ?string $site = null;

    /**
     * Send to these addresses (comma-separated) instead of the configured
     * recipients. The report is not marked as sent, so the scheduled run still goes out.
     */
    public ?string $to = null;

    /**
     * Build the report and print a summary without archiving or emailing it.
     */
    public bool $dryRun = false;

    /**
     * Send again even if this period's report has already gone.
     */
    public bool $force = false;

    /**
     * Pretend it is this date (`YYYY-MM-DD`), to rebuild a past period.
     */
    public ?string $date = null;

    /**
     * Where `preview` writes: a `.html` file for the email, `.pdf` for the attachment.
     */
    public ?string $output = null;

    /**
     * @return list<string>
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);

        return match ($actionID) {
            'send' => [...$options, 'frequency', 'site', 'to', 'dryRun', 'force', 'date'],
            'preview' => [...$options, 'frequency', 'site', 'date', 'output'],
            default => $options,
        };
    }

    /**
     * Build, archive and email the report for each reporting site.
     */
    public function actionSend(): int
    {
        if (!in_array($this->frequency, ComparisonReport::FREQUENCIES, true)) {
            $this->stderr("--frequency must be weekly or monthly.\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        $settings = $this->plugin()->getSettings();

        if (!in_array($this->frequency, $settings->getReportFrequencies(), true)) {
            $this->stdout("{$this->frequency} reports are turned off in the settings.\n");

            return ExitCode::OK;
        }

        $sites = $this->sites($settings);

        if ($sites === []) {
            $this->stdout("No sites are set up for scheduled reports (the reportSites setting).\n");

            return ExitCode::OK;
        }

        $to = $this->to !== null ? Settings::splitEmails($this->to) : null;
        $now = $this->now();

        if ($now === null) {
            return ExitCode::USAGE;
        }

        foreach ($sites as $site) {
            $this->stdout($this->reports()->run($site, $this->frequency, $now, $to, $this->dryRun, $this->force) . "\n");
        }

        return ExitCode::OK;
    }

    /**
     * Write a report to a file without archiving or sending it.
     */
    public function actionPreview(): int
    {
        $sites = $this->sites($this->plugin()->getSettings(), true);
        $now = $this->now();

        if ($sites === [] || $now === null) {
            $this->stderr("Pass --site, or list sites in the reportSites setting.\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        $site = $sites[0];
        $report = $this->reports()->build($site, $this->frequency, $now);
        $output = $this->output ?? Craft::$app->getPath()->getTempPath() . '/' . str_replace('.pdf', '.html', $this->reports()->filename($site, $report));

        if (str_ends_with($output, '.pdf')) {
            $content = $this->reports()->renderPdf($site, $report);

            if ($content === null) {
                $this->stderr("No PDF renderer is registered (Reports::EVENT_RENDER_PDF). Use a .html output instead.\n", Console::FG_RED);

                return ExitCode::UNAVAILABLE;
            }
        } else {
            $content = $this->reports()->renderEmail($site, $report);
        }

        file_put_contents($output, $content);
        $this->stdout("{$report->periodLabel} vs {$report->previousLabel} → {$output}\n", Console::FG_GREEN);

        foreach ($report->errors as $error) {
            $this->stderr("  ! {$error}\n", Console::FG_YELLOW);
        }

        return ExitCode::OK;
    }

    /**
     * Delete archived reports older than the reportArchiveDays setting.
     */
    public function actionPrune(): int
    {
        $this->stdout('Deleted ' . $this->reports()->prune() . " archived reports.\n");

        return ExitCode::OK;
    }

    /**
     * @return list<Site>
     */
    private function sites(Settings $settings, bool $allowAny = false): array
    {
        $sitesService = Craft::$app->getSites();

        if ($this->site !== null) {
            $site = $sitesService->getSiteByHandle($this->site);

            if ($site === null) {
                $this->stderr("Unknown site: {$this->site}\n", Console::FG_RED);

                return [];
            }

            if (!$allowAny && !$settings->isReportingEnabled($site->handle)) {
                $this->stderr("{$site->handle} is not in the reportSites setting.\n", Console::FG_YELLOW);

                return [];
            }

            return [$site];
        }

        return array_values(array_filter(array_map(
            static fn(string $handle): ?Site => $sitesService->getSiteByHandle($handle),
            $settings->reportSites,
        )));
    }

    private function now(): ?DateTimeImmutable
    {
        $timezone = new DateTimeZone(Craft::$app->getTimeZone());

        if ($this->date === null) {
            return new DateTimeImmutable('now', $timezone);
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $this->date, $timezone);

        if ($date === false) {
            $this->stderr("--date must be YYYY-MM-DD.\n", Console::FG_RED);

            return null;
        }

        return $date;
    }

    private function reports(): Reports
    {
        return $this->plugin()->getReports();
    }

    private function plugin(): Plugin
    {
        return Plugin::getInstance();
    }
}
