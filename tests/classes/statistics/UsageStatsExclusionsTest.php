<?php

/**
 * @file tests/classes/statistics/UsageStatsExclusionsTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsExclusionsTest
 *
 * @ingroup tests_classes_statistics
 *
 * @brief Tests the site-specific exclusions from the usage stats in config.inc.php:
 *  the IPs that are not logged, and the file with the user agents of further bots,
 *  which only adds to the COUNTER list if it can be read.
 */

namespace PKP\tests\classes\statistics;

use APP\core\Application;
use APP\jobs\statistics\ProcessUsageStatsLogFile;
use APP\statistics\StatisticsHelper;
use Exception;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\config\Config;
use PKP\core\Core;
use PKP\jobs\statistics\PKPProcessUsageStatsLogFile;
use PKP\statistics\PKPStatisticsHelper;
use PKP\task\FileLoader;
use PKP\tests\DatabaseTestCase;

#[CoversClass(PKPStatisticsHelper::class)]
#[CoversClass(Core::class)]
#[CoversClass(PKPProcessUsageStatsLogFile::class)]
class UsageStatsExclusionsTest extends DatabaseTestCase
{
    private const LOAD_ID = 'usage_events_20200112.log';

    private ?string $userAgentsFile = null;

    /** The [statistics] settings of the installation, restored after the test */
    private ?array $statisticsConfig = null;

    protected function getAffectedTables(): array
    {
        return [
            'usage_stats_total_temporary_records',
            'usage_stats_unique_item_investigations_temporary_records',
            'usage_stats_unique_item_requests_temporary_records',
            'usage_stats_institution_temporary_records',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->statisticsConfig = Config::getData()['statistics'] ?? null;
    }

    protected function tearDown(): void
    {
        $configData = &Config::getData();
        if ($this->statisticsConfig === null) {
            unset($configData['statistics']);
        } else {
            $configData['statistics'] = $this->statisticsConfig;
        }
        if ($this->userAgentsFile) {
            @unlink($this->userAgentsFile);
        }
        @unlink($this->getDispatchFilePath());
        parent::tearDown();
    }

    public static function ipRangeProvider(): array
    {
        return [
            'same IPv4' => ['192.0.2.10', '192.0.2.10', true],
            'other IPv4' => ['192.0.2.11', '192.0.2.10', false],
            'IPv4 in /24' => ['198.51.100.77', '198.51.100.0/24', true],
            'IPv4 not in /24' => ['198.51.101.1', '198.51.100.0/24', false],
            'IPv6 in /32' => ['2001:db8::1', '2001:db8::/32', true],
            'IPv6 not in /32' => ['2001:db9::1', '2001:db8::/32', false],
            'same IPv6, other notation' => ['2001:0db8:0000:0000:0000:0000:0000:0001', '2001:db8::1', true],
            'IPv4 and IPv6' => ['192.0.2.10', '::ffff:192.0.2.10', false],
            'invalid range' => ['192.0.2.10', 'abc', false],
            'invalid IP' => ['', '0.0.0.0/0', false],
            'IPv4 wildcard' => ['192.0.2.77', '192.0.2.*', true],
            'IPv4 not in wildcard' => ['192.0.3.77', '192.0.2.*', false],
            'IPv4 in range' => ['192.0.2.50', '192.0.2.1 - 192.0.2.50', true],
            'IPv4 after range' => ['192.0.2.51', '192.0.2.1-192.0.2.50', false],
            'IPv4 in range over several octets' => ['192.0.3.4', '192.0.2.200 - 192.0.4.10', true],
            'IPv4 in range with wildcards' => ['192.0.3.255', '192.0.2.* - 192.0.3.*', true],
            'IPv6 in range' => ['2001:db8::ff', '2001:db8::1 - 2001:db8::1:0', true],
        ];
    }

    #[DataProvider('ipRangeProvider')]
    public function testIsIpInRange(string $ip, string $range, bool $expected): void
    {
        $this->assertSame($expected, StatisticsHelper::isIpInRange($ip, $range));
    }

    public function testIsIpExcluded(): void
    {
        $this->assertFalse(StatisticsHelper::isIpExcluded('192.0.2.10'));

        $configData = &Config::getData();
        $configData['statistics']['excluded_ips'] = ' 192.0.2.10,198.51.100.0/24 , 2001:db8::/32, 203.0.113.* , 192.0.2.100 - 192.0.2.110';
        $this->assertTrue(StatisticsHelper::isIpExcluded('198.51.100.77'));
        $this->assertFalse(StatisticsHelper::isIpExcluded('192.0.2.11'));
        $this->assertTrue(StatisticsHelper::isIpExcluded('::ffff:198.51.100.77'));
        $this->assertFalse(StatisticsHelper::isIpExcluded('::ffff:192.0.2.11'));
    }

    public function testBotRegexps(): void
    {
        $errorLog = tempnam(sys_get_temp_dir(), 'errorLog');
        $previousErrorLog = ini_set('error_log', $errorLog);
        try {
            $botRegexps = Core::getBotRegexps($this->createUserAgentsFile("# comment\n\nMyCrawler\n/^Monitor\\//\nChecker/1.0\nAlready\\/escaped\nBackslash\\\\/slash\nBroken(\n"));
            $errors = file_get_contents($errorLog);
        } finally {
            ini_set('error_log', $previousErrorLog);
            @unlink($errorLog);
        }

        $this->assertSame(['/MyCrawler/', '/^Monitor\\//', '/Checker\\/1.0/', '/Already\\/escaped/', '/Backslash\\\\\\/slash/'], $botRegexps);
        $this->assertStringContainsString('/Broken(/', $errors);
        $this->assertTrue(Core::matchesBotRegexps('Mozilla/5.0 (compatible; mycrawler/1.0)', $botRegexps));
        $this->assertTrue(Core::matchesBotRegexps('Monitor/2.1', $botRegexps));
        $this->assertFalse(Core::matchesBotRegexps('Mozilla/5.0 Monitor/2.1', $botRegexps));
        $this->assertTrue(Core::matchesBotRegexps('Checker/1.0 (uptime)', $botRegexps));
        $this->assertTrue(Core::matchesBotRegexps('Already/escaped', $botRegexps));
        $this->assertTrue(Core::matchesBotRegexps('Backslash\\/slash', $botRegexps));
    }

    /**
     * Without the bot list, all bots would be counted: the processing has to fail instead
     */
    public function testBotListThatCannotBeReadIsAnError(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('/nonexistent/COUNTER_Robots_list.txt');
        Core::getBotRegexps('/nonexistent/COUNTER_Robots_list.txt');
    }

    public function testProcessingSkipsTheBotsOfTheUserAgentsFile(): void
    {
        // ExampleReader is not in the COUNTER list
        $this->createLogFile(['Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'Mozilla/5.0 (X11; Linux x86_64) ExampleReader/3.2']);

        (new ProcessUsageStatsLogFile(self::LOAD_ID))->handle();
        $this->assertSame(2, DB::table('usage_stats_total_temporary_records')->where('load_id', self::LOAD_ID)->count());

        $configData = &Config::getData();
        $configData['statistics']['user_agents_file'] = $this->createUserAgentsFile("ExampleReader\n");
        (new ProcessUsageStatsLogFile(self::LOAD_ID))->handle();
        $this->assertSame(1, DB::table('usage_stats_total_temporary_records')->where('load_id', self::LOAD_ID)->count());
    }

    public function testProcessingUsesTheCounterListIfTheUserAgentsFileCannotBeRead(): void
    {
        $this->createLogFile(['Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'Mozilla/5.0 (X11; Linux x86_64) ExampleReader/3.2', 'MyCrawler/1.0']);
        $configData = &Config::getData();
        $configData['statistics']['user_agents_file'] = '/nonexistent/bot_user_agents.txt';

        $errorLog = ini_set('error_log', '/dev/null');
        try {
            (new ProcessUsageStatsLogFile(self::LOAD_ID))->handle();
        } finally {
            ini_set('error_log', $errorLog);
        }
        // MyCrawler is in the COUNTER list
        $this->assertSame(2, DB::table('usage_stats_total_temporary_records')->where('load_id', self::LOAD_ID)->count());
    }


    private function createUserAgentsFile(string $content): string
    {
        $this->userAgentsFile = tempnam(sys_get_temp_dir(), 'botUserAgents');
        file_put_contents($this->userAgentsFile, $content);
        return $this->userAgentsFile;
    }

    /**
     * Create a log file in the dispatch folder with one visit of the context's index page per user agent
     */
    private function createLogFile(array $userAgents): void
    {
        $contextIdColumn = Application::getContextDAO()->primaryKeyColumn;
        $contextId = DB::table(Application::getContextDAO()->tableName)->min($contextIdColumn);
        if (!$contextId) {
            $this->markTestSkipped('Needs a context.');
        }
        $this->mockRequest();
        $lines = [];
        foreach ($userAgents as $i => $userAgent) {
            $lines[] = json_encode([
                'time' => '2020-01-12 10:0' . $i . ':00',
                'ip' => hash('sha256', 'ip' . $i),
                'userAgent' => $userAgent,
                'canonicalUrl' => 'https://example.org/index.php/test/index',
                'assocType' => Application::getContextAssocType(),
                'contextId' => (int) $contextId,
                'submissionId' => null,
                'representationId' => null,
                'submissionFileId' => null,
                'fileType' => null,
                'country' => null,
                'region' => null,
                'city' => null,
                'institutionIds' => [],
                'version' => Application::get()->getCurrentVersion()->getVersionString(),
                'issueId' => null,
                'issueGalleyId' => null,
                'chapterId' => null,
                'seriesId' => null,
            ]);
        }
        file_put_contents($this->getDispatchFilePath(), implode("\n", $lines) . "\n");
    }

    private function getDispatchFilePath(): string
    {
        return StatisticsHelper::getUsageStatsDirPath() . '/' . FileLoader::FILE_LOADER_PATH_DISPATCH . '/' . self::LOAD_ID;
    }
}
