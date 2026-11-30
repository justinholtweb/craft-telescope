# Telescope

Per-entry Google Analytics 4 reporting inside the Craft CMS control panel.

Telescope answers the question editors actually ask — *how is this page doing?* — without
making them leave Craft, learn the GA4 interface, or be given a Google account at all. Open an
entry, see its page views, visitors, sessions, engagement, traffic sources and referrers for
that entry's URL.

- **Free**, and free of PHP dependencies. It talks to the Google Analytics Data API directly —
  no Metrix, no third-party analytics plugin, no Google client library.
- **Craft 5**, PHP 8.2+.

## What you get

| Where | What |
| --- | --- |
| **Analytics field** | A full report — overview cards, a timeline chart, and breakdowns by location, traffic source, referring page and landing page — anywhere you add it to a field layout. |
| **Entry sidebar** | An optional compact summary on every entry, with no field layout changes at all. |
| **Telescope dashboard** | Site-wide totals, a traffic-over-time chart, and breakdowns by source, device, country and browser — plus the most-viewed pages. Filterable by site and period. |
| **Dashboard widget** | "Top pages" on the Craft dashboard. |
| **Download PDF** | One click, built in the browser — chart included. |
| **Print view** | A clean, standalone report page, with no JavaScript involved. |
| **Console commands** | Connection diagnostics, one-off reports, and cache warming for cron. |
| **Twig API** | `craft.telescope.*` for surfacing the same numbers on the front end. |

## Installation

```bash
composer require justinholtweb/craft-telescope
php craft plugin/install telescope
```

## Connecting to Google Analytics

Telescope uses a **Google service account** — the credential type designed for server-to-server
access. No browser consent flow, no refresh token to expire.

1. In the [Google Cloud console](https://console.cloud.google.com/), create (or pick) a project
   and **enable the Google Analytics Data API**.
2. Create a **service account**, then create a **JSON key** for it and download the file.
3. In Google Analytics, go to **Admin → Property access management** and add the service
   account's email address (`something@your-project.iam.gserviceaccount.com`) as a **Viewer**.
4. In Craft, go to **Settings → Plugins → Telescope** and fill in:
   - **Service account credentials** — paste the JSON, or give the path to the key file.
   - **GA4 property ID** — the numeric ID from **Admin → Property details**. This is *not* the
     `G-XXXXXXX` measurement ID.
5. Hit **Test connection**.

### Keeping the key out of project config

Both fields accept environment variables, which is the right place for a private key:

```dotenv
# .env
GOOGLE_ANALYTICS_CREDENTIALS="/path/to/service-account.json"
GOOGLE_ANALYTICS_PROPERTY_ID="123456789"
```

Then enter `$GOOGLE_ANALYTICS_CREDENTIALS` and `$GOOGLE_ANALYTICS_PROPERTY_ID` in the settings.

### OAuth instead

If you already have an OAuth client and refresh token for the Analytics API, switch
**Authentication method** to *OAuth refresh token* and supply the client ID, client secret and
refresh token. A service account is the better default; this exists so an existing set of
credentials does not have to be thrown away.

## The dashboard

**Telescope** in the control panel sidebar opens a site-wide dashboard for the selected site and
period: headline totals (views, visitors, new visitors, sessions, average session, engagement and
bounce), a zoomable traffic-over-time chart, breakdowns of traffic sources, devices, top countries
and browsers, and the most-viewed pages.

Each panel is one GA4 API call, so the whole screen is seven calls, cached for **Cache duration**.
Panels can be switched off individually under **Dashboard panels** — see [Settings](#settings).

Share percentages on the breakdown panels are shares *of the rows shown*, not of the whole
property: those reports are capped at **Table rows**, so a long tail is excluded rather than
silently folded into the visible rows.

## Showing reports to editors

**As a field.** Create a new field of type **Analytics** and add it to any entry type's field
layout. It stores nothing — adding or removing it never touches your content tables — and
renders the live report for whatever element it is attached to.

**Without touching field layouts.** Turn on **Show on all entries** in the settings for a
compact summary in every entry's sidebar, optionally limited to chosen sections.

Either way, an editor needs the **View analytics reports** permission.

## Settings

| Setting | Default | Notes |
| --- | --- | --- |
| Authentication method | Service account | Or OAuth refresh token. |
| Service account credentials | — | JSON, a file path, or an env var holding either. |
| GA4 property ID | — | Numeric. Per-site overrides available on multi-site installs. |
| Per-site service accounts | — | Multi-site, service account mode. For sites reporting into a different GA4 account. |
| Per-site refresh tokens | — | Multi-site, OAuth mode. For sites authorised by a different Google account. |
| Filter by hostname | Off | Turn on when several Craft sites report into one GA4 property. |
| Default period | Last 28 days | Also accepts a raw GA4 date such as `90daysAgo`. |
| Path match type | Exact | Or *begins with* / *contains*, for section-wide roll-ups. |
| Include query strings | Off | Off means `/blog?page=2` counts towards `/blog`. |
| Report sections | All six | Each section is one API call — switch off what you don't need. |
| Dashboard panels | All five | Which panels the dashboard draws. Each is a further API call on that screen. |
| Table rows | 10 | Rows in each breakdown table, and in the dashboard's panels. |
| Cache duration | 600s | Reports are cached; the Data API is rate limited. |
| Widget rows | 10 | Pages listed in the dashboard widget. |

### Multi-site

Sites can each point at their own GA4 property (**Per-site property IDs**), or share one
property. If they share one, turn on **Filter by hostname** — otherwise `/about` on every site
is the same page path and their numbers will be added together.

When those properties live in different Google accounts — separate clients, separate Google
Cloud projects — one credential will not read them all. Give the sites that differ their own:

| Auth mode | Per-site setting | What stays shared |
| --- | --- | --- |
| Service account | **Per-site service accounts** | — |
| OAuth refresh token | **Per-site refresh tokens** | The client ID and secret: one application, one consent screen. What differs is which Google account authorised it. |

Leave a site blank and it uses the credential above, so the common case — one identity, several
properties — stays a single field. Sites sharing a credential also share one access token and
its refresh, rather than each holding its own.

**Test connection** runs against one site at a time on a multi-site install; pick the site
beside the button. `telescope/analytics/check --site=<handle>` does the same from the console.

In `config/telescope.php`, both maps are keyed by site handle, just like `sitePropertyIds`:

```php
return [
    '*' => [
        'authMode' => 'oauth',
        'clientId' => '$GOOGLE_ANALYTICS_CLIENT_ID',
        'clientSecret' => '$GOOGLE_ANALYTICS_CLIENT_SECRET',
        'refreshToken' => '$GOOGLE_ANALYTICS_REFRESH_TOKEN',
        'propertyId' => '123456789',
        'sitePropertyIds' => [
            'shop' => '987654321',
        ],
        'siteRefreshTokens' => [
            'shop' => '$GOOGLE_ANALYTICS_SHOP_REFRESH_TOKEN',
        ],
    ],
];
```

## Console commands

```bash
# Verify credentials, property access and API connectivity — every site, or one
php craft telescope/analytics/check
php craft telescope/analytics/check --site=shop

# One entry's report, by ID or by URL/path
php craft telescope/analytics/show 1234
php craft telescope/analytics/show /about --period=last90days

# The property's most-viewed pages
php craft telescope/analytics/top-pages --limit=25

# Pre-fetch reports so editors never wait on a cold cache (good cron fodder)
php craft telescope/analytics/warm news --limit=100

# Drop every cached report
php craft telescope/analytics/clear-cache
```

All commands accept `--site=<handle>`; the reporting ones also accept `--period=`.

## Scheduled reports

Telescope can email a weekly and a monthly report and keep every one in an archive under
**Telescope → Reports**. A report compares one closed period with the one before it: last
Monday–Sunday against the week before, last calendar month against the month before. It has:

- **Headline numbers** (views, visitors, new visitors, sessions, engagement, session length,
  bounce rate), each with last period's value and the change, coloured good or bad.
- **Page views by day**, with this period and the last one overlaid.
- **Top pages**, **Trending up** (biggest rises in views) and **Declining** (biggest falls,
  including pages that dropped to nothing).
- **Low engagement**: pages with steady traffic but a low engagement rate.
- Any **tables your site adds** (see the events below).

The email is a short summary. The PDF attachment and the archive screen show everything.

Turn it on in `config/telescope.php`:

```php
'reportSites' => ['default'],                    // which sites get reports
'reportRecipients' => '$TELESCOPE_REPORT_RECIPIENTS', // comma-separated; env vars work
'siteReportRecipients' => ['shop' => 'shop-team@example.com'],
'reportFrequencies' => ['weekly', 'monthly'],
'reportTrends' => [
    'minBaselineViews' => 20,     // ignore pages under this in both periods
    'minEngagementViews' => 50,   // judge engagement only above this
    'lowEngagementRate' => 0.35,  // "low" means under 35% engaged sessions
    'limit' => 10,                // rows per list
],
'reportArchiveDays' => 400,      // 0 keeps reports forever
```

Then schedule the command. Running it twice for the same period does nothing, because the
archive is unique per site, frequency and period:

```
0 7 * * 1  php craft telescope/reports/send --frequency=weekly
0 7 1 * *  php craft telescope/reports/send --frequency=monthly
0 3 * * 0  php craft telescope/reports/prune
```

```bash
# Build without saving or sending, and print a summary
php craft telescope/reports/send --frequency=weekly --dry-run

# Send to yourself. The scheduled send still goes out.
php craft telescope/reports/send --frequency=monthly --to=me@example.com

# Rebuild a past period
php craft telescope/reports/send --frequency=weekly --date=2026-11-02 --force

# Write the email (or, with a PDF renderer, the PDF) to a file
php craft telescope/reports/preview --frequency=weekly --site=default --output=/tmp/weekly.html
```

A report costs four Data API calls (totals and timeline for each period), plus a paginated
per-page breakdown for each period and one call for page titles. The per-page breakdowns are
cached and exposed as `Plugin::getInstance()->getAnalytics()->getPageMetrics($siteId, $period)`,
so integrations that run straight afterwards get them for free.

### PDFs

Telescope has no PHP dependencies, so it renders the PDF's HTML (table-based, inline styles,
written for mPDF and Dompdf) and asks your site to turn it into bytes. With no handler, the
email goes out without an attachment.

```php
use justinholtweb\telescope\events\RenderReportPdfEvent;
use justinholtweb\telescope\services\Reports;

Event::on(Reports::class, Reports::EVENT_RENDER_PDF, function(RenderReportPdfEvent $event) {
    $mpdf = new \Mpdf\Mpdf(['tempDir' => Craft::$app->getPath()->getTempPath()]);
    $mpdf->WriteHTML($event->html);
    $event->pdf = $mpdf->Output('', 'S');
});
```

### Adding your own tables

`Reports::EVENT_DEFINE_SECTIONS` passes every page's metrics for both periods, keyed by
normalised path, so you can join them to your own content without extra API calls:

```php
use justinholtweb\telescope\events\DefineReportSectionsEvent;
use justinholtweb\telescope\helpers\PathHelper;
use justinholtweb\telescope\reports\ReportTable;

Event::on(Reports::class, Reports::EVENT_DEFINE_SECTIONS, function(DefineReportSectionsEvent $event) {
    $rows = [];
    foreach (Entry::find()->section('products')->siteId($event->site->id)->all() as $product) {
        $path = PathHelper::pathFromUrl($product->getUrl());
        if ($path !== null && !isset($event->pages[$path])) {
            $rows[] = ['title' => $product->title, 'url' => $product->getCpEditUrl()];
        }
    }

    $event->tables[] = new ReportTable(
        handle: 'unseenProducts',
        title: 'Products nobody viewed',
        columns: ['title' => 'Product'],
        rows: $rows,
    );
});
```

A row's `url` links its first cell. `Reports::EVENT_BEFORE_SEND` lets you change the
recipients or subject, or cancel a send.

## Twig

```twig
{% set report = craft.telescope.report(entry) %}

{{ report.overview.views|number_format }} views
{{ craft.telescope.duration(report.overview.averageSessionDuration) }} average session
{{ craft.telescope.percent(report.overview.engagementRate) }} engaged

{{ craft.telescope.chart(report.timeline)|raw }}

{% for page in craft.telescope.topPages(null, 'last7days', 5) %}
    {{ page.title }} — {{ page.views }}
{% endfor %}
```

`craft.telescope.report(element, period)` and `craft.telescope.reportForUrl(url, siteId, period)`
both return a `PageReport` with `overview`, `timeline`, `geography`, `sources`, `referrers`,
`landingPages` and `errors`.

## How page matching works

Telescope reports on the **page path** of an element's URL — `https://example.com/about/`
becomes `/about`. Trailing slashes are trimmed and query strings dropped, because a GA4 exact
match on `/about/` will not find hits recorded against `/about`.

If reports come back empty for a page you know gets traffic, check in GA4 (**Reports →
Engagement → Pages and screens**) what path is actually recorded, then adjust **Path match
type** or **Include query strings** to suit.

## Front-end libraries

The report screens load five pinned libraries from jsDelivr:

| Library | Used for |
| --- | --- |
| Chart.js 4.4.0 | The timeline chart, and the dashboard's breakdown charts |
| Hammer.js 2.0.8 + chartjs-plugin-zoom 2.0.1 | Drag, scroll and pinch zooming on the timeline chart |
| html2canvas 1.4.1 + jsPDF 2.5.1 | The **Download PDF** button |

They load only on screens that actually draw charts — the dashboard, an entry's report, the
Analytics field — so an entry showing just the compact sidebar panel does not pay for them.
Nothing is loaded on the front end.

If your control panel runs under a content security policy that forbids third-party scripts, or
it has to work offline, use the **Print** view instead: it renders the same report — chart
included, as server-generated SVG — with no JavaScript at all.

## Caching and quota

Every report section is a separate Data API call, so a full page report costs six and the
dashboard costs seven. Both are cached for ten minutes by default and served from cache
thereafter; failures are never cached, so fixing a credential problem takes effect immediately.
On a busy site, run `telescope/analytics/warm` from cron, and trim **Report sections** and
**Dashboard panels** to what you actually read.

## Troubleshooting

**"That looks like a measurement ID"** — you have entered `G-XXXXXXX`. Telescope needs the
numeric property ID from **Admin → Property details**.

**"User does not have sufficient permissions for this property"** — the service account email
has not been added under **Admin → Property access management**.

**"invalid_grant … account not found"** — the key has been revoked or belongs to a deleted
service account. It can also mean the server's clock is out of sync.

**Everything reports zero** — the page path Telescope is matching does not match what GA4
recorded. Run `php craft telescope/analytics/show <id>` to see the path being queried.

## Development

```bash
composer install
composer test      # Pest
composer phpstan
composer ecs
```

The test suite runs without booting Craft: the plugin's logic lives in plain PHP classes behind
seams for HTTP, tokens and the clock, so the whole suite runs in under a second.

## License

[The Craft License](LICENSE.md). Telescope is free.
