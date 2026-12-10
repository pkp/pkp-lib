<?php

/**
 * @file classes/services/PKPStatsSushiService.php
 *
 * Copyright (c) 2022 Simon Fraser University
 * Copyright (c) 2022 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PKPStatsSushiService
 *
 * @ingroup services
 *
 * @brief Helper class that encapsulates COUNTER R5 SUSHI statistics business logic
 */

namespace PKP\services;

use APP\core\Application;
use PKP\db\DAORegistry;
use PKP\services\queryBuilders\PKPStatsSushiQueryBuilder;
use PKP\site\VersionDAO;

class PKPStatsSushiService
{
    /**
     * Get a QueryBuilder object with the passed args
     */
    public function getQueryBuilder(array $args = []): PKPStatsSushiQueryBuilder
    {
        $statsQB = new PKPStatsSushiQueryBuilder();
        $statsQB
            ->filterByContexts($args['contextIds'])
            ->filterByInstitution((int) $args['institutionId'])
            ->before($args['dateEnd'])
            ->after($args['dateStart']);

        if (!empty($args['yearsOfPublication'])) {
            $statsQB->filterByYOP($args['yearsOfPublication']);
        }
        if (!empty($args['submissionIds'])) {
            $statsQB->filterBySubmissions($args['submissionIds']);
        }

        return $statsQB;
    }

    /**
     * Do usage stats data already exist for the given month
     *
     * @param string $month Month in the form YYYYMM
     */
    public function monthExists(string $month): bool
    {
        $statsQB = new PKPStatsSushiQueryBuilder();
        return $statsQB->monthExists($month);
    }

    /**
     * Were the daily usage stats of the given month deleted already, in a table that has monthly usage stats of the month
     *
     * @param string $month Month in the form YYYYMM
     */
    public function dailyMetricsDeleted(string $month): bool
    {
        $statsQB = new PKPStatsSushiQueryBuilder();
        return $statsQB->dailyMetricsDeleted($month);
    }

    /**
     * Get earliest date, the COUNTER R5 (introduced in the release 3.4.0.) counting started at
     * The start date is determined in classes/migration/upgrade/v3_4_0/I8508_ConvertCurrentLogFile.php
     *
     * @return string Date formatted as Y-m-d
     */
    public function getEarliestDate(): string
    {
        $siteSettingsDate = Application::get()->getRequest()->getSite()->getData('counterR5StartDate');
        if (isset($siteSettingsDate)) {
            return $siteSettingsDate;
        }
        /** @var VersionDAO */
        $versionDao = DAORegistry::getDAO('VersionDAO');
        return $versionDao->getInstallationDate(3400);
    }

    /**
     * Delete daily usage metrics for a month
     *
     * @param string $month Month in the form YYYYMM
     *
     * @deprecated 3.5 Use deleteCompiledDailyMetrics(), which keeps the daily usage metrics if the monthly ones were not compiled from them.
     */
    public function deleteDailyMetrics(string $month): void
    {
        $statsQB = new PKPStatsSushiQueryBuilder();
        $statsQB->deleteDailyMetrics($month);
    }

    /**
     * Delete monthly usage metrics for a month
     *
     * @param string $month Month in the form YYYYMM
     */
    public function deleteMonthlyMetrics(string $month): void
    {
        $statsQB = new PKPStatsSushiQueryBuilder();
        $statsQB->deleteMonthlyMetrics($month);
    }

    /**
     * Aggregate daily usage metrics by a month
     *
     * @param string $month Month in the form YYYYMM
     */
    public function addMonthlyMetrics(string $month): void
    {
        $statsQB = new PKPStatsSushiQueryBuilder();
        $statsQB->addMonthlyMetrics($month);
    }

    /**
     * Compile the monthly usage metrics of a month from its daily usage metrics.
     * Without daily metrics, e.g. when they were already deleted, the existing monthly metrics are kept.
     *
     * @param string $month Month in the form YYYYMM
     */
    public function compileMonthlyMetrics(string $month): void
    {
        $statsQB = new PKPStatsSushiQueryBuilder();
        $statsQB->compileMonthlyMetrics($month);
    }

    /**
     * Delete the daily usage metrics of a month, but only if the monthly usage metrics were compiled from them.
     * Otherwise they are needed to compile the monthly usage metrics again.
     *
     * Each table is checked and deleted on its own, so a table that is done stays done.
     *
     * @param string $month Month in the form YYYYMM
     * @param ?string $dailyTable One of the COUNTER daily tables, or null for both
     *
     * @return bool False if the daily usage metrics of a table are kept because they differ from the monthly ones
     */
    public function deleteCompiledDailyMetrics(string $month, ?string $dailyTable = null): bool
    {
        $statsQB = new PKPStatsSushiQueryBuilder();
        return $statsQB->deleteCompiledDailyMetrics($month, $dailyTable);
    }

    /**
     * Get the months that have daily usage metrics before the given date
     *
     * @param string $date Date in the form YYYY-MM-DD
     * @param ?string $dailyTable One of the COUNTER daily tables, or null for both
     *
     * @return string[] Months in the form YYYYMM
     */
    public function getDailyMetricsMonthsBefore(string $date, ?string $dailyTable = null): array
    {
        $statsQB = new PKPStatsSushiQueryBuilder();
        return $statsQB->getDailyMetricsMonthsBefore($date, $dailyTable);
    }
}
