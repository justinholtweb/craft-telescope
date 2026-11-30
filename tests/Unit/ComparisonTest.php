<?php

declare(strict_types=1);

use justinholtweb\telescope\ga4\Period;
use justinholtweb\telescope\reports\ComparisonReport;
use justinholtweb\telescope\reports\PageMetrics;
use justinholtweb\telescope\reports\ReportBuilder;
use justinholtweb\telescope\reports\ReportOptions;
use justinholtweb\telescope\reports\ReportTable;
use justinholtweb\telescope\reports\TrendAnalyzer;
use justinholtweb\telescope\reports\TrendOptions;
use justinholtweb\telescope\tests\Support\FakeHttpClient;
use justinholtweb\telescope\tests\Support\Ga4;

/**
 * A per-page response: each entry is [path, views, sessions, engagementRate].
 *
 * @param list<array{0: string, 1: int, 2: int, 3: float}> $pages
 * @return array<string, mixed>
 */
function pagesResponse(array $pages, ?int $rowCount = null): array
{
    $response = Ga4::response(['pagePath'], PageMetrics::METRICS, array_map(
        static fn(array $page): array => [[$page[0]], [$page[1], $page[1], 0, $page[2], 60, $page[3], 1 - $page[3]]],
        $pages,
    ));

    if ($rowCount !== null) {
        $response['rowCount'] = $rowCount;
    }

    return $response;
}

function comparisonBuilder(FakeHttpClient $http): ReportBuilder
{
    return new ReportBuilder(fakeClient($http), new ReportOptions());
}

function pages(array $views): array
{
    return array_map(static fn(int $v): PageMetrics => new PageMetrics(views: $v, sessions: $v, engagementRate: 0.6), $views);
}

// pageMetrics() ---------------------------------------------------------------

it('reads every page with its full metrics', function() {
    $http = (new FakeHttpClient())->queueJson(pagesResponse([['/a', 100, 80, 0.5], ['/b', 40, 30, 0.7]]));

    $pages = comparisonBuilder($http)->pageMetrics(Period::create('2026-11-23', '2026-11-29'));

    expect(array_keys($pages))->toBe(['/a', '/b'])
        ->and($pages['/a']->views)->toBe(100)
        ->and($pages['/b']->engagementRate)->toBe(0.7)
        ->and($http->requestBody(0)['dimensions'])->toBe([['name' => 'pagePath']])
        ->and($http->requestBody(0))->not->toHaveKey('offset');
});

it('pages through results until GA4 runs out', function() {
    $http = (new FakeHttpClient())
        ->queueJson(pagesResponse([['/a', 100, 80, 0.5], ['/b', 50, 40, 0.5]], rowCount: 3))
        ->queueJson(pagesResponse([['/c', 10, 8, 0.5]], rowCount: 3));

    $pages = comparisonBuilder($http)->pageMetrics(Period::create('2026-11-23', '2026-11-29'));

    expect($pages)->toHaveCount(3)
        ->and($http->requestCount())->toBe(2)
        ->and($http->requestBody(1)['offset'])->toBe(2);
});

it('stops at the row cap', function() {
    $http = (new FakeHttpClient())->queueJson(pagesResponse([['/a', 100, 80, 0.5], ['/b', 50, 40, 0.5]], rowCount: 500));

    $pages = comparisonBuilder($http)->pageMetrics(Period::create('2026-11-23', '2026-11-29'), max: 2);

    expect($pages)->toHaveCount(2)
        ->and($http->requestCount())->toBe(1)
        ->and($http->requestBody(0)['limit'])->toBe(2);
});

it('merges the two spellings of one path, weighting rates by sessions', function() {
    $http = (new FakeHttpClient())->queueJson(pagesResponse([['/a', 30, 30, 0.2], ['/a/', 10, 10, 0.6]]));

    $pages = comparisonBuilder($http)->pageMetrics(Period::create('2026-11-23', '2026-11-29'));

    expect($pages)->toHaveCount(1)
        ->and($pages['/a']->views)->toBe(40)
        ->and($pages['/a']->sessions)->toBe(40)
        ->and($pages['/a']->engagementRate)->toEqualWithDelta(0.3, 0.0001);
});

it('looks up the most-viewed title for each path in one request', function() {
    $http = (new FakeHttpClient())->queueJson(Ga4::response(['pagePath', 'pageTitle'], ['screenPageViews'], [
        [['/a/', 'Current title'], [90]],
        [['/a', 'Old title'], [10]],
        [['/b', '(not set)'], [5]],
    ]));

    $titles = comparisonBuilder($http)->titlesForPaths(['/a', '/b'], Period::create('2026-11-23', '2026-11-29'));

    expect($titles)->toBe(['/a' => 'Current title'])
        ->and($http->requestBody(0)['dimensionFilter']['filter']['inListFilter']['values'])
        ->toBe(['/a', '/a/', '/b', '/b/']);
});

// TrendAnalyzer ---------------------------------------------------------------

it('ranks gainers and decliners by absolute change', function() {
    $trends = new TrendAnalyzer(
        pages(['/up-big' => 500, '/up-small' => 60, '/down' => 20, '/steady' => 100]),
        pages(['/up-big' => 100, '/up-small' => 30, '/down' => 200, '/steady' => 100, '/gone' => 80]),
    );

    expect(array_column($trends->gainers(), 'path'))->toBe(['/up-big', '/up-small'])
        ->and(array_column($trends->decliners(), 'path'))->toBe(['/down', '/gone'])
        ->and($trends->decliners()[1]['views'])->toBe(0)
        ->and($trends->decliners()[0]['changePercent'])->toEqualWithDelta(-90.0, 0.001);
});

it('ignores movement below the baseline floor', function() {
    $trends = new TrendAnalyzer(pages(['/tiny' => 3]), pages(['/tiny' => 1]), new TrendOptions(minBaselineViews: 20));

    expect($trends->gainers())->toBe([]);
});

it('has no percentage for a page that had no views before', function() {
    $trends = new TrendAnalyzer(pages(['/new' => 50]), []);

    expect($trends->gainers()[0]['changePercent'])->toBeNull();
});

it('lists busy pages with poor engagement', function() {
    $current = [
        '/busy-bad' => new PageMetrics(views: 400, sessions: 300, engagementRate: 0.2),
        '/busy-good' => new PageMetrics(views: 900, sessions: 700, engagementRate: 0.7),
        '/quiet-bad' => new PageMetrics(views: 10, sessions: 10, engagementRate: 0.1),
    ];

    $trends = new TrendAnalyzer($current, [], new TrendOptions(minEngagementViews: 50, lowEngagementRate: 0.35));

    expect(array_column($trends->lowEngagement(), 'path'))->toBe(['/busy-bad']);
});

it('caps every list at the limit', function() {
    $current = pages(array_combine(array_map(fn($i) => "/p{$i}", range(1, 30)), range(100, 129)));

    $trends = new TrendAnalyzer($current, [], new TrendOptions(limit: 5));

    expect($trends->topPages())->toHaveCount(5)
        ->and($trends->gainers())->toHaveCount(5)
        ->and($trends->topPages()[0]['path'])->toBe('/p30');
});

// buildComparison() -----------------------------------------------------------

it('builds a comparison from totals, timelines and the page maps', function() {
    $http = (new FakeHttpClient())
        ->queueJson(Ga4::overview(views: 1200, sessions: 900))
        ->queueJson(Ga4::overview(views: 1000, sessions: 800))
        ->queueJson(Ga4::timeline([['20261123', 200, 150]]))
        ->queueJson(Ga4::timeline([['20261116', 150, 100]]));

    $current = Period::create('2026-11-23', '2026-11-29', 'Nov 23 – 29, 2026');

    $report = comparisonBuilder($http)->buildComparison(
        ComparisonReport::WEEKLY,
        $current,
        $current->precedingPeriod(),
        pages(['/a' => 300]),
        pages(['/a' => 100]),
    );

    expect($report->hasErrors())->toBeFalse()
        ->and($report->totals->views)->toBe(1200)
        ->and($report->previousTotals->views)->toBe(1000)
        ->and($report->periodStart)->toBe('2026-11-23')
        ->and($report->previousLabel)->toBe('Nov 16 – 22, 2026')
        ->and($report->timeline[0]['date'])->toBe('2026-11-23')
        ->and($report->gainers[0]['path'])->toBe('/a')
        ->and($report->cards()[0])->toMatchArray(['key' => 'views', 'good' => true])
        ->and($report->cards()[0]['change'])->toEqualWithDelta(20.0, 0.001);
});

it('keeps the totals when the timeline fails', function() {
    $http = (new FakeHttpClient())
        ->queueJson(Ga4::overview(views: 1200))
        ->queueJson(Ga4::overview(views: 1000))
        ->queueJson(Ga4::error('Quota exhausted', 'RESOURCE_EXHAUSTED'), 429)
        ->alwaysJson(Ga4::error('Quota exhausted', 'RESOURCE_EXHAUSTED'), 429);

    $current = Period::create('2026-11-23', '2026-11-29');
    $report = comparisonBuilder($http)->buildComparison('weekly', $current, $current->precedingPeriod(), [], []);

    expect($report->totals->views)->toBe(1200)
        ->and($report->timeline)->toBe([])
        ->and($report->hasErrors())->toBeTrue();
});

// ComparisonReport ------------------------------------------------------------

it('treats a falling bounce rate as good news', function() {
    $report = new ComparisonReport('weekly', '2026-11-23', '2026-11-29', 'a', 'b',
        totals: new PageMetrics(bounceRate: 0.3),
        previousTotals: new PageMetrics(bounceRate: 0.5),
    );

    $bounce = array_values(array_filter($report->cards(), fn($c) => $c['key'] === 'bounce'))[0];

    expect($bounce['good'])->toBeTrue();
});

it('round-trips through an array, host tables and titles included', function() {
    $report = (new ComparisonReport('monthly', '2026-11-01', '2026-11-30', 'November 2026', 'October 2026',
        totals: new PageMetrics(views: 10),
        topPages: [['path' => '/a', 'title' => '', 'views' => 10]],
    ))
        ->withTitles(['/a' => 'Page A'])
        ->withTables([new ReportTable('stale', 'Stale listings', ['title' => 'Listing'], [['title' => 'X', 'url' => 'https://x.test']])]);

    $copy = ComparisonReport::fromArray(json_decode(json_encode($report->toArray()), true));

    expect($copy->toArray())->toBe($report->toArray())
        ->and($copy->topPages[0]['title'])->toBe('Page A')
        ->and($copy->tables[0]->rows[0]['url'])->toBe('https://x.test')
        ->and($copy->paths())->toBe(['/a']);
});

it('survives a malformed archive', function() {
    $report = ComparisonReport::fromArray(['tables' => 'nope', 'topPages' => [1, 2], 'totals' => null]);

    expect($report->tables)->toBe([])
        ->and($report->topPages)->toBe([])
        ->and($report->totals->views)->toBe(0);
});

// Per-path breakdowns ---------------------------------------------------------

it('builds a gap-free daily series for each path in one request', function() {
    $http = (new FakeHttpClient())->queueJson(Ga4::response(['date', 'pagePath'], ['screenPageViews'], [
        [['20261123', '/a'], [5]],
        [['20261123', '/a/'], [2]],
        [['20261125', '/a'], [4]],
    ]));

    $timelines = comparisonBuilder($http)->timelineForPaths(['/a', '/b'], Period::create('2026-11-23', '2026-11-25'));

    expect($http->requestCount())->toBe(1)
        ->and($timelines['/a'])->toBe([
            ['date' => '2026-11-23', 'views' => 7],
            ['date' => '2026-11-24', 'views' => 0],
            ['date' => '2026-11-25', 'views' => 4],
        ])
        ->and(array_column($timelines['/b'], 'views'))->toBe([0, 0, 0]);
});

it('ranks the top sources for each path', function() {
    $http = (new FakeHttpClient())->queueJson(Ga4::response(['pagePath', 'sessionSource'], ['sessions'], [
        [['/a', 'google'], [40]],
        [['/a', '(direct)'], [30]],
        [['/a/', 'google'], [5]],
        [['/a', 'bing'], [3]],
        [['/b', 'landsearch.com'], [9]],
    ]));

    $sources = comparisonBuilder($http)->sourcesForPaths(['/a', '/b', '/c'], Period::create('2026-11-23', '2026-11-29'), perPath: 2);

    expect($sources['/a'])->toBe([['source' => 'google', 'sessions' => 45], ['source' => 'Direct', 'sessions' => 30]])
        ->and($sources['/b'][0]['source'])->toBe('landsearch.com')
        ->and($sources['/c'])->toBe([]);
});

it('keeps host table columns in order through a store that sorts JSON keys', function() {
    $table = new ReportTable('t', 'T', ['title' => 'Listing', 'agent' => 'Agent', 'daysOnMarket' => 'Days', 'share' => 'Of typical']);
    $data = $table->toArray();

    // Simulate MySQL's JSON normalisation of every object in the payload.
    $sortKeys = function($value) use (&$sortKeys) {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            uksort($value, fn($a, $b) => [strlen((string)$a), (string)$a] <=> [strlen((string)$b), (string)$b]);
        }
        return array_map($sortKeys, $value);
    };

    expect(array_keys(ReportTable::fromArray($sortKeys($data))->columns))->toBe(['title', 'agent', 'daysOnMarket', 'share']);
});

it('still reads columns archived as a map', function() {
    expect(ReportTable::fromArray(['columns' => ['a' => 'A', 'b' => 'B']])->columns)->toBe(['a' => 'A', 'b' => 'B']);
});
