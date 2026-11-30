<?php

declare(strict_types=1);

use justinholtweb\telescope\ga4\Period;

it('accepts the three date formats GA4 understands', function() {
    expect(Period::isValidDate('today'))->toBeTrue()
        ->and(Period::isValidDate('yesterday'))->toBeTrue()
        ->and(Period::isValidDate('7daysAgo'))->toBeTrue()
        ->and(Period::isValidDate('365daysAgo'))->toBeTrue()
        ->and(Period::isValidDate('2026-01-31'))->toBeTrue();
});

it('rejects dates GA4 would reject', function(string $date) {
    expect(Period::isValidDate($date))->toBeFalse();
})->with([
    'last week',
    'daysAgo',
    '-7daysAgo',
    '2026-13-01',
    '2026-02-30',
    '26-01-01',
    '',
]);

it('builds a period from two dates', function() {
    $period = Period::create('30daysAgo', 'yesterday');

    expect($period->startDate)->toBe('30daysAgo')
        ->and($period->endDate)->toBe('yesterday')
        ->and($period->toArray())->toBe(['startDate' => '30daysAgo', 'endDate' => 'yesterday']);
});

it('defaults the end date to today', function() {
    expect(Period::create('7daysAgo')->endDate)->toBe('today');
});

it('refuses to build a period from an invalid date', function() {
    Period::create('sometime last year');
})->throws(InvalidArgumentException::class, 'Invalid GA4 start date');

it('exposes presets with labels', function() {
    $options = Period::presetOptions();

    expect($options)->toHaveKey('last28days')
        ->and($options['last28days'])->toBe('Last 28 days')
        ->and($options['allTime'])->toBe('All time');
});

it('builds a preset period', function() {
    $period = Period::preset('last90days');

    expect($period->startDate)->toBe('90daysAgo')
        ->and($period->label)->toBe('Last 90 days')
        ->and($period->handle)->toBe('last90days');
});

it('starts the all-time period at the earliest date the API accepts', function() {
    expect(Period::preset('allTime')->startDate)->toBe(Period::EARLIEST_DATE)
        ->and(Period::EARLIEST_DATE)->toBe('2015-08-14');
});

it('rejects an unknown preset', function() {
    Period::preset('lastFortnight');
})->throws(InvalidArgumentException::class, 'Unknown period preset');

it('resolves a preset handle', function() {
    expect(Period::resolve('last7days')->handle)->toBe('last7days');
});

it('resolves a raw GA4 date', function() {
    $period = Period::resolve('45daysAgo');

    expect($period->startDate)->toBe('45daysAgo')
        ->and($period->handle)->toBeNull();
});

it('falls back when the value is empty or nonsense', function(?string $value) {
    expect(Period::resolve($value)->handle)->toBe('last28days');
})->with([null, '', '   ', 'not a period']);

it('uses the supplied fallback before the built-in default', function() {
    expect(Period::resolve('nonsense', 'last7days')->handle)->toBe('last7days');
});

it('falls through a nonsense fallback to the default rather than throwing', function() {
    // A site owner can type anything into the default-period setting, and that
    // value is used as the fallback everywhere.
    expect(Period::resolve(null, 'also nonsense')->handle)->toBe('last28days');
});

it('accepts a raw date as the fallback', function() {
    expect(Period::resolve('', '90daysAgo')->startDate)->toBe('90daysAgo');
});

it('uses the preset handle as its cache key', function() {
    expect(Period::preset('last30days')->cacheKey())->toBe('last30days');
});

it('builds a cache key from the dates when there is no preset', function() {
    expect(Period::create('2026-01-01', '2026-02-01')->cacheKey())->toBe('2026-01-01_2026-02-01');
});

it('gives different periods different cache keys', function() {
    expect(Period::preset('last7days')->cacheKey())
        ->not->toBe(Period::preset('last30days')->cacheKey());
});

it('gives the previous Monday-to-Sunday week', function(string $now, string $start, string $end) {
    $period = Period::previousWeek(new DateTimeImmutable($now));

    expect($period->startDate)->toBe($start)
        ->and($period->endDate)->toBe($end);
})->with([
    'on a Monday' => ['2026-11-30 07:00', '2026-11-23', '2026-11-29'],
    'mid-week' => ['2026-12-02 15:30', '2026-11-23', '2026-11-29'],
    'on a Sunday' => ['2026-12-06 23:59', '2026-11-23', '2026-11-29'],
    'across a year' => ['2027-01-04 07:00', '2026-12-28', '2027-01-03'],
]);

it('gives the previous calendar month', function(string $now, string $start, string $end) {
    $period = Period::previousMonth(new DateTimeImmutable($now));

    expect($period->startDate)->toBe($start)
        ->and($period->endDate)->toBe($end);
})->with([
    'on the 1st' => ['2026-12-01 07:00', '2026-11-01', '2026-11-30'],
    'on the 31st' => ['2026-03-31 12:00', '2026-02-01', '2026-02-28'],
    'in January' => ['2027-01-15', '2026-12-01', '2026-12-31'],
]);

it('labels closed ranges for people', function(string $start, string $end, string $label) {
    expect(Period::between(new DateTimeImmutable($start), new DateTimeImmutable($end))->label)->toBe($label);
})->with([
    ['2026-11-16', '2026-11-22', 'Nov 16 – 22, 2026'],
    ['2026-10-26', '2026-11-01', 'Oct 26 – Nov 1, 2026'],
    ['2026-12-28', '2027-01-03', 'Dec 28, 2026 – Jan 3, 2027'],
    ['2026-11-01', '2026-11-30', 'November 2026'],
    ['2026-11-05', '2026-11-05', 'Nov 5, 2026'],
]);

it('steps a week back by its own length', function() {
    $previous = Period::create('2026-11-23', '2026-11-29')->precedingPeriod();

    expect($previous->startDate)->toBe('2026-11-16')
        ->and($previous->endDate)->toBe('2026-11-22');
});

it('steps a calendar month back to the whole previous month', function() {
    $previous = Period::create('2026-03-01', '2026-03-31')->precedingPeriod();

    expect($previous->startDate)->toBe('2026-02-01')
        ->and($previous->endDate)->toBe('2026-02-28')
        ->and($previous->label)->toBe('February 2026');
});

it('counts the days in a closed range', function() {
    expect(Period::create('2026-02-01', '2026-02-28')->days())->toBe(28);
});

it('has no preceding period for a relative range', function() {
    Period::preset('last7days')->precedingPeriod();
})->throws(InvalidArgumentException::class, 'relative');

it('refuses a range that ends before it starts', function() {
    Period::between(new DateTimeImmutable('2026-11-02'), new DateTimeImmutable('2026-11-01'));
})->throws(InvalidArgumentException::class);
