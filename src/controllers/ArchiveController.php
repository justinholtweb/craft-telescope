<?php

declare(strict_types=1);

namespace justinholtweb\telescope\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\telescope\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The scheduled-report archive in the control panel.
 */
class ArchiveController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requirePermission(Plugin::PERMISSION_VIEW);

        return true;
    }

    public function actionIndex(): Response
    {
        $sites = Craft::$app->getSites()->getEditableSites();
        $siteNames = [];

        foreach ($sites as $site) {
            $siteNames[$site->id] = $site->name;
        }

        return $this->renderTemplate('telescope/archive/index', [
            'reports' => Plugin::getInstance()->getReports()->findAll(array_keys($siteNames)),
            'siteNames' => $siteNames,
            'settings' => Plugin::getInstance()->getSettings(),
        ]);
    }

    public function actionView(int $id): Response
    {
        $row = $this->findReport($id);
        $site = Craft::$app->getSites()->getSiteById($row['siteId']);
        $reports = Plugin::getInstance()->getReports();

        return $this->renderTemplate('telescope/archive/view', [
            'row' => $row,
            'report' => $row['report'],
            'site' => $site,
            'chart' => $reports->chartDataUri($row['report']),
            'canPdf' => $reports->hasEventHandlers($reports::EVENT_RENDER_PDF),
        ]);
    }

    /**
     * Re-render an archived report as a PDF, from the stored numbers.
     */
    public function actionPdf(int $id): Response
    {
        $row = $this->findReport($id);
        $site = Craft::$app->getSites()->getSiteById($row['siteId']);
        $reports = Plugin::getInstance()->getReports();

        if ($site === null) {
            throw new NotFoundHttpException('Site not found.');
        }

        $pdf = $reports->renderPdf($site, $row['report']);

        if ($pdf === null) {
            throw new NotFoundHttpException('No PDF renderer is available.');
        }

        return $this->response->sendContentAsFile($pdf, $reports->filename($site, $row['report']), [
            'mimeType' => 'application/pdf',
            'inline' => true,
        ]);
    }

    /**
     * @return array{id: int, siteId: int, frequency: string, periodStart: string, sentAt: string|null, recipients: string|null, dateCreated: string, report: \justinholtweb\telescope\reports\ComparisonReport}
     */
    private function findReport(int $id): array
    {
        $row = Plugin::getInstance()->getReports()->find($id);

        if ($row === null) {
            throw new NotFoundHttpException('Report not found.');
        }

        $site = Craft::$app->getSites()->getSiteById($row['siteId']);

        if ($site === null || !in_array($site->id, Craft::$app->getSites()->getEditableSiteIds(), true)) {
            throw new ForbiddenHttpException('You cannot view reports for this site.');
        }

        return $row;
    }
}
