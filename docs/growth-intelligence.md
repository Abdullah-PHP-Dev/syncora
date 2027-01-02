# AI Business Growth Intelligence (free onboarding analysis)

Flow: registration (optional `business_url`) → email verification → welcome modal → `/{locale}/growth-report` → `/{locale}/connections`.
Nothing is fetched before the email is confirmed and the report page is opened. Without an address the old flow is unchanged.

## Parts (`app/Services/Growth`)

| Class | Job |
|---|---|
| `GrowthAnalyzer` | Eligibility, start, the chain of steps, atomic claims, retries, final status |
| `UrlInspector`, `HostResolver`, `SafeFetcher`, `BoundedStream` | Address rules and SSRF protection: public DNS only, pinned connection, every redirect re-checked, size and time limits |
| `SiteCrawler`, `PageReader` | robots.txt, homepage, up to 3 internal pages, sitemap, 8 link checks; HTML is reduced to facts and dropped |
| `SeoAudit`, `GrowthScore` | Fixed rules, no AI |
| `BusinessFacts`, `GrowthAi`, `Recommendations` | Citable facts, the one AI request, answer checks, rule-based replacements |
| `GrowthPresenter` | What the browser may see |

Tables: `growth_analyses`, `growth_analysis_modules`, `growth_usage` (every AI / external call with tokens and cost).

## Running

Steps are `RunGrowthStep` jobs on `GROWTH_QUEUE` (default `default`), each under 80 s. If no worker moves an analysis for 6 s, the open
progress page runs the next steps after its response (`GROWTH_AUTO_RUN`). Claims are atomic, so both can be active. A step whose worker died is taken over after 85 s.

## Scores

SEO: every check has a weight (`SeoAudit::CHECKS`); pass = full, warning = half, fail = 0; checks that could not be made are left out.

Business Growth Score = weighted average of the categories that have data. No data lowers coverage, never the score; below 50% coverage no score is shown.

| Category | Weight | Rule |
|---|---|---|
| Website | 25 | HTTPS 40, mobile viewport 30, first response 30 (under 1 s) / 15 (under 3 s); averaged with PageSpeed when available |
| SEO | 30 | SEO score |
| Social | 15 | Platforms linked: 1 = 50, 2 = 70, 3 = 85, 4+ = 100; none found = no data |
| Information | 20 | Name, description, contact, offering, location: 20 each |
| Content activity | 10 | Always "no data" from public pages |

Confidence: high = 85%+ coverage and 3+ pages, medium = 65%+, else low.

## AI and cost

One Gemini request; a second only after a failed or unusable answer. Before each request its worst case must fit `GROWTH_AI_BUDGET` (analysis) and
`GROWTH_AI_DAILY_BUDGET` (everyone). Timeouts are booked at the worst case. Recommendations are kept only if they cite a collected fact, name an existing
feature and contain no number that was not supplied. Customer AI credits are not involved. `php artisan growth:costs --days=30` shows the figures.

When changing `GROWTH_AI_MODEL`, change `GROWTH_AI_INPUT_PRICE` and `GROWTH_AI_OUTPUT_PRICE` with it.

## Settings (all optional; defaults in `config/growth.php`)

`GROWTH_ENABLED`, `GROWTH_ELIGIBLE_DAYS` (30), `GROWTH_MAX_RUNS` (3), `GROWTH_QUEUE`, `GROWTH_AUTO_RUN`, `GROWTH_AI_ENABLED`, `GROWTH_AI_MODEL`, `GROWTH_AI_INPUT_PRICE`,
`GROWTH_AI_OUTPUT_PRICE`, `GROWTH_AI_THINKING`, `GROWTH_AI_BUDGET` (0.05), `GROWTH_AI_DAILY_BUDGET` (5), `GROWTH_PAGESPEED_ENABLED`, `GROWTH_PAGESPEED_DAILY_LIMIT`, `GROWTH_INTERNAL_PAGES` (max 3), `GROWTH_LINK_CHECKS`.

## Limits

Social profiles are not read (platform terms): a profile address gives a limited report without AI or score. Sites that render only with JavaScript show little.
Competitor research is not built: the report shows a fixed "advanced insights" card. Infrastructure cost is not measured.
