# OAuth Token Lifecycle — Audit (2026-12-07)

Read-only audit of the code on branch `token-management`, written before any implementation change.
Token counts come from the local database (aggregates only; no token values were read).

## 1. What exists today

**Storage.**
- Two tables hold tokens, and both encrypt every token at rest (`TolerantEncrypted` cast, hidden from serialization):
  - `social_accounts` (one row per asset) holds `access_token`, `refresh_token`, `asset_token`, `user_token`, `expires_at`, `is_token_valid` and `scopes`.
  - `social_connections` (one row per consent) holds `access_token`, `refresh_token`, `token_secret`, `expires_at`, `refresh_expires_at`, `granted_scopes`, `capabilities`, `status`, `last_checked_at`, `last_refreshed_at`, `last_error` and `revoked_at`.
- Workspaces are `users` rows; every row carries `user_id` and `workspace_id`.

**Source of truth.** For most platforms the *asset* row holds the live token. The connection only mirrors it (`MirroredTokenDriver::validate`). Module services refresh the asset's copy themselves.

**Status.** `connections:check-status` runs hourly. It has two passes:
- An expiry pass, which reads the database only (`SocialConnection::statusFor`).
- A provider-validation pass, which runs once per connection per day.

A status change fires the bell and email notifications (`NotificationHooks` → `ConnectionNotifications`): "expiring" 7 days ahead, and "reconnect required".

**Refresh.** Refresh happens only on demand, inside the service that is about to make a call. No scheduled job refreshes tokens. There are 17 separate refresh implementations:

| Provider | Where it refreshes today | Lock | Saves rotated refresh token | Saves refresh-token expiry |
|---|---|---|---|---|
| X (OAuth 2) | `XPostService::ensureValidToken`, `XMessagingService::ensureFreshToken` | no | yes | — |
| TikTok Login Kit | `TiktokPostService::refreshAccountToken` | no | yes | **no** |
| TikTok Business user (comments) | `TiktokCommentsService::refreshToken` | no | yes | **no** |
| LinkedIn | `LinkedInPostService` (×2), `LinkedinAdService::refreshToken` | no | yes | **no** |
| Pinterest | `PinterestPostService::ensureValidToken` | no | **no** | **no** |
| Snapchat | `SnapchatAdsApi` (locked), `SnapchatAdService::refreshToken` (not locked) | partial | yes; the unlocked path writes `null` if none is returned | — |
| Threads | `ThreadsPostService::refreshAccountToken` (`th_refresh_token`) | no | n/a | n/a |
| Instagram Login | `InstagramPostService::ensureValidToken` (`ig_refresh_token`) | no | n/a | n/a |
| Facebook / Instagram-via-Page | `MetaPostService`, `InstagramPostService` (`fb_exchange_token` on the **Page** token) | no | n/a | n/a |
| Google | `GoogleApi` (connection-level, good error handling), `GoogleAdsApi`, `GoogleAdsApiTrait`, `YoutubePostService` (×2), `GooglePostService`, `GoogleDriver` | no | yes | — |

## 2. Problems found (why customers have to reconnect)

1. **No proactive refresh.**
   - Threads and Instagram Login tokens last 60 days. They can be refreshed any time after they are 24 hours old, but today they are only refreshed when the customer posts. An account that doesn't post for 60 days dies and has to be reconnected.
   - The hourly check then warns "expiring" 7 days ahead, even though the token could have been renewed automatically.
2. **Rotating refresh tokens race.**
   - X, TikTok, Pinterest and Snapchat issue a new refresh token on each refresh and invalidate the old one.
   - X refreshes the same account row from two services (posting and DMs) with no lock. Two concurrent refreshes mean the loser presents a spent refresh token, gets `invalid_grant`, and the account is marked invalid.
   - TikTok, LinkedIn and Pinterest have the same unlocked pattern.
3. **Pinterest drops the rotated refresh token.** `PinterestPostService` saves only `access_token`. Once the old refresh token is spent, the next refresh fails, and the customer must reconnect.
4. **The unlocked Snapchat path can null the refresh token.** `SnapchatAdService::refreshToken` writes `$data['refresh_token']` unconditionally.
5. **Refresh-token expiry is never stored on refresh.**
   - TikTok, LinkedIn and Pinterest return `refresh_expires_in` / `refresh_token_expires_in`, but nothing saves it after a refresh. The Hub can't warn honestly, and can't tell "refresh token about to lapse" from "fine".
   - Several paths also hard-code lifetimes (`?? 86400`, `?? 2592000`) instead of reading the response.
6. **Meta Page tokens get a false 60-day expiry.**
   - The Facebook callback stores the *user* token's 60-day expiry on Page and Instagram-via-Page rows. Page tokens derived from a long-lived user token don't expire on a timer.
   - After 60 days, `MetaPostService` / `InstagramPostService` call `fb_exchange_token` with the **Page** token, which is not a documented use. If that fails, the post is marked failed.
   - Separately, the `meta.login` connection is judged by the user token's expiry. At day 60 it becomes `needs_reauth`, all its assets get `is_token_valid = false`, and `ConnectionService::tokenFor()` stops returning Page tokens.
   - The combined effect: Facebook and Instagram publishing tends to break every 60 days even though the Page tokens would still work. (Ad accounts genuinely need the user token, which Meta does not let a server extend.)
7. **Refreshed tokens are never written back to the connection.** The services write only the asset row. The connection learns the new token only at the next daily validation, so its `expires_at` is stale in between.
8. **No retry after a 401.** A call that fails because the access token expired mid-flight is not refreshed and retried. It simply fails.
9. **Logging.** Two paths log the full provider response body on failure (`TiktokCommentsService`, `YoutubePostService`). Provider error bodies don't normally echo tokens, but those logs are not sanitized.

Already sound (kept as is):
- Encryption at rest.
- Tokens hidden from JSON.
- Tenant scoping by `user_id`.
- `GoogleApi`'s refresh with `invalid_grant` → `needs_reauth`.
- `SnapchatAdsApi`'s lock.
- X OAuth 1.0a (X Ads) tokens, which never expire and must not be touched.

## 3. Local data snapshot (counts only)

- 15 assets across 13 platform/type groups, and 11 connections. All assets are linked to a connection.
- Facebook Page, Instagram and ad-account rows all carry the same date, 2027-01-13: the user token's expiry (finding 6).
- 1 X row without an expiry: OAuth 1.0a (X Ads).
- 1 TikTok row without an expiry or refresh token: TikTok Business advertiser token, which doesn't expire.

## 4. Provider facts used (verify against current docs before relying on numbers)

All lifetimes are read from each token response or from Meta's `debug_token`. When the provider gives no lifetime, the expiry is stored as unknown (null). The numbers below are never written to the database (decision D3).

| Provider | Access token | Refresh | Rotation |
|---|---|---|---|
| Facebook Page (from long-lived user token) | no timer | none needed | — |
| Facebook user token | ~60 days | **not extendable server-side**: customer re-login | — |
| Instagram Login | 60 days | `ig_refresh_token` once ≥24h old | — |
| Threads | 60 days | `th_refresh_token` once ≥24h old | — |
| TikTok Login Kit | `expires_in` (24h legacy) | `refresh_token`, `refresh_expires_in` (180–365 days) | yes |
| TikTok Business user (tt_user) | `expires_in` | `refresh_token`, `refresh_token_expires_in` | yes |
| LinkedIn | ~60 days | only for apps approved for programmatic refresh; refresh token ~365 days, not extended | may |
| Pinterest | `expires_in` | `refresh_token_expires_in` | yes |
| Snapchat | ~30 min | refresh token | may |
| X OAuth 2 | 2h | `offline.access` refresh | yes |
| X OAuth 1.0a | no expiry | — | — |
| Google | 1h | refresh token; dies after ~6 months unused, on revoke, or after 7 days for "Testing" apps | no |

---

# Implementation (2026-12-07)

## Design

- **`OAuthTokenManager`** (`app/Services/Tokens`) is the entry point for services:
  - `ensureFresh()`: refresh on demand before a call.
  - `forceRefresh()`: refresh after a provider rejected the token.
  - `refreshIfDue()`: the scheduler's proactive refresh.
  - `withFreshToken()`: on a 401, refresh once and retry once.
- **`TokenRefreshService`** is the engine:
  - It takes one cache lock per consent (`oauth-token:c{connection}`).
  - It re-reads the tokens after taking the lock. When another worker already refreshed, that token is reused.
  - It saves the new tokens in one transaction to the asset, every sibling row holding the same token (same consent; for pre-Hub rows, same workspace), and the connection.
  - It records `last_refreshed_at`, `last_refresh_attempt_at`, `refresh_failures` and `refresh_error`.
- **Refreshers** (`app/Services/Tokens/Refreshers`) contain one class per provider token type. They only talk to the provider. Each declares a `RefreshPolicy`, and lifetimes are read from the response.
- **Who has to act** depends on the outcome:
  - A rejected grant (`invalid_grant`, OAuth error 190, a lapsed 60-day token) sets `needs_reauth` or `revoked`. The existing notification hook then tells the customer, once.
  - An outage, a rate limit or **our own** bad client credentials is recorded as a failure and retried quietly, with backoff of 15 min → 30 min → 1 h … capped at 24 h. Customers are never asked to reconnect for these.
- **`ConnectionHealth`** gives each connection a safe state for the Hub: connected, expiring_soon, refreshing, refresh_failed, reauthorization_required, permission_revoked or disconnected. It also exposes `automatic_refresh`, `renewal` and `last_refreshed_at`. The stored `status` values are unchanged, so existing readers behave the same.

## Provider capability matrix

| Provider | Automatic | Mechanism | Scheduled refresh |
|---|---|---|---|
| Facebook Pages / Instagram via Page / WhatsApp | not needed | Page token; expiry from `debug_token` (normally none) | — |
| Facebook user token (ad accounts) | **no** | tracked separately (D1); Meta offers no server-side extension | none: the customer signs in again |
| Instagram Login | yes | `ig_refresh_token` | 20 days before lapse (token ≥24h old) |
| Threads | yes | `th_refresh_token` | 20 days before lapse (token ≥24h old) |
| TikTok Login Kit | yes | refresh_token, rotating | **on demand only** |
| TikTok comments (Business user) | yes | tt_user refresh, rotating | **on demand only** |
| TikTok Business advertiser | not needed | token doesn't expire | — |
| LinkedIn (posting / ads apps) | yes, **only with a refresh token** (approved apps) | refresh_token | 7 days before access-token lapse |
| LinkedIn without a refresh token | **no** | reauthorization fallback | warned 7 days ahead |
| Pinterest | yes | refresh_token, rotating | 5 days before access-token lapse |
| Snapchat | yes | refresh_token | **on demand only** |
| X OAuth 2 (posting + DMs) | yes, with `offline.access` | refresh_token, single-use | 90-day keep-alive |
| X OAuth 1.0a (X Ads) | not needed | no expiry | — |
| Google (YouTube, Ads, GA4, Search Console, Business Profile) | yes | refresh_token | 90-day keep-alive |

"On demand" means the token is refreshed by the manager just before an API call, when the stored access token is expired or within 5 minutes of expiring, or after a 401.

## Changed refresh paths

These go through the manager:
- `XPostService` and `XMessagingService` (shared lock).
- `TiktokPostService` and `TiktokCommentsService`.
- `LinkedInPostService` (×2) and `LinkedinAdService`.
- `PinterestPostService`.
- `SnapchatAdService` and `SnapchatAdsApi`.
- `ThreadsPostService`.
- `InstagramPostService`: Instagram Login only. The Page branch no longer calls `fb_exchange_token`.
- `MetaPostService`: the `fb_exchange_token` call on Page tokens is removed.
- `FacebookAdService` / `MetaAdsGraph`: the automatic exchange is removed (D3, below).

Google's per-service refreshes are left as they were (non-rotating, working). The scheduled keep-alive uses the manager.

---

# Final decisions (round 2, 2026-12-07)

## D1. Facebook Pages are separate from Facebook Ads

**Pages (and Instagram via Page, WhatsApp)**
- At sign-in, each Page token's expiry is asked from Meta (`debug_token`) and stored as returned. That is normally "never", stored as null. The Page no longer inherits the user token's 60-day date.
- Page tokens are never exchanged.
- The `meta.login` connection's status follows the earliest **Page** expiry, or stays active when the Pages have none. The Hub shows the same date.
- Invalidation and revocation stay separate:
  - Meta error 190 on validation with a working Page token means only the user token lapsed. Pages stay connected and only ads stop.
  - Subcode 458 (the app was removed) revokes the whole consent.
- `connections:verify-meta-tokens` corrects rows saved before this change. It is a dry run by default; `--apply` writes. It only changes rows Meta reports as valid.

**Ads (the user token)**
- The user token is tracked on the connection: `expires_at` and the new `ads_authorization_failed_at`.
- `SocialConnection::adsAuthorizationStatus()` is active, expiring or needs_reauth.
- When it lapses, only ad accounts are invalidated. `ConnectionService::tokenFor()` and `ensure('ads')` refuse ad accounts, and the customer gets one notification ("Facebook Ads sign-in expired"). A new sign-in clears the flag.
- The Hub shows "Facebook Ads sign-in is valid for N more days (Meta requires a new sign-in after that)".

**System User investigation (not implemented)**
- Facebook Login for Business can issue a **business integration system-user token** for assets the customer's Business Manager owns. Meta documents it as non-expiring by default; one integration guide says 60 days unless configured otherwise.
- Limits:
  - It needs a "Facebook Login for Business" configuration and App Review for the system-user flow.
  - It only covers business-owned ad accounts, not personal ad accounts.
  - It ends when the customer removes the app or the system user.
- Customers without a Business Manager would still need the 60-day user sign-in. So it can only be an optional, per-customer path, not a replacement.
- It needs a live test on our app before any decision.

**Instagram Login and Threads** keep their refresh endpoints, renewed 20 days before the 60-day lapse.

## D2. Timezone

- `config/app.php` `timezone` stays **UTC**. Stored timestamps, the database and the scheduler are unchanged.
- `app.display_timezone` (env `APP_DISPLAY_TIMEZONE`, default `Asia/Riyadh`) is used only to format customer-facing dates (`ConnectionHealth::display()`: Hub "last refreshed" and "expires" labels).

## D3. No invented expiries; no Facebook Ads auto-exchange

- Removed `FacebookAdService::refreshToken()` and the `MetaAdsGraph` call to it. A Facebook Ads token past the expiry Meta reported now asks the customer to reconnect. It no longer silently exchanges the token and stores a guessed 1-hour expiry.
- The one-time short-to-long exchange at **connect** stays. That is the documented flow.
- Expiries are saved only when returned (`expires_in`, `refresh_expires_in` …) or verified (`debug_token`). Otherwise they are stored as null:
  - Refreshers have no default lifetimes.
  - A refreshed access token never keeps the old token's date.
  - A new refresh token never keeps the old refresh token's date.
- The same rule applies to the Threads, Instagram Login, Instagram messaging and LinkedIn callbacks.

## AR1. Refresh frequency audit

| | X OAuth 2 | TikTok Login Kit / Business user | Snapchat |
|---|---|---|---|
| Access token lifetime | 2 h (`expires_in`) | 24 h (`expires_in`) | ~1 h (`expires_in`) |
| Refresh token lifetime | ~6 months; not returned by the API | 180–365 days (read from Login Kit `refresh_expires_in`); Business: `refresh_token_expires_in` | not documented |
| Rotation | yes: single-use, a new one each refresh | yes: a new one each refresh | not documented; treated as possibly rotating |
| Refresh resets refresh-token expiry | yes, a new token with a new lifetime | **no**: counted from the original authorization | unknown |
| Periodic refresh needed | only against long idleness | **no**: refreshing does not extend the consent | no evidence |
| Previous policy | weekly keep-alive | weekly keep-alive | weekly keep-alive |
| **New policy** | 90-day keep-alive + on demand | **on demand only** | **on demand only** |

- Each refresh of a rotating token is a chance to lose it, for example a crash between the provider's answer and our save. Fewer refreshes mean less risk and fewer API calls.
- On-demand refreshes are serialized by the per-consent lock, so concurrent requests never consume the same refresh token twice.
- Also changed:
  - Google keep-alive goes from 30 to 90 days. Google's idle limit is 6 months.
  - Pinterest's 14-day keep-alive is dropped; Pinterest still renews 5 days before the access token lapses.
  - The generic "refresh when the refresh token is within 14 days of its end" rule is removed, because refreshing doesn't extend TikTok's. Lapsing consents surface through the expiry warnings instead.

## AR2. Rollout controls

All are in `config/token_refresh.php`. They govern **only** the scheduled run; on-demand refresh before API calls is always on (it already existed per service).

| Setting (env) | Default | Purpose |
|---|---|---|
| `TOKEN_REFRESH_SCHEDULED` | `false` | Scheduler runs `connections:refresh-tokens` only when true |
| `TOKEN_REFRESH_MAX_PER_RUN` | 25 | At most N consents per 30-minute run, soonest expiry first (`--limit` overrides) |
| `TOKEN_REFRESH_PROVIDERS` | all | Comma list of refresher keys: `x`, `tiktok.login_kit`, `tiktok.business_user`, `snapchat`, `pinterest`, `linkedin`, `google`, `threads`, `instagram.login` |
| `TOKEN_REFRESH_WORKSPACES` | all | Comma list of `users.id` (canary workspaces) |
| `TOKEN_REFRESH_SPREAD_SECONDS` | 300 | Queued jobs are delayed evenly over this window |
| `TOKEN_REFRESH_PROBE_WORKSPACES` | none | Workspaces `connections:token-probe` may touch |

**Commands**
- `connections:token-health` (read-only) reports:
  - flags, queue connection and cache store;
  - pending and failed refresh jobs, the last attempt, and connections backing off;
  - status counts;
  - credentials that don't decrypt with the current APP_KEY;
  - assets linked to another workspace's connection;
  - consents whose assets hold different refresh tokens.

  It exits 1 on any blocking problem and never prints tokens.
- `connections:token-probe {connection}`:
  - Only for connections in a probe workspace. It force-refreshes **one** connection, then re-validates it with the provider.
  - It reports rotation (by 8-character SHA-256 fingerprints), expiry before and after, and the status.
- `connections:refresh-tokens --dry-run` lists what the next run would do.
- `connections:verify-meta-tokens [--apply] [--workspace=] [--limit=]` checks and corrects Page expiries (D1).

## AR3. Production data safety

1. **Back up the production database** before migrating, for example `mysqldump --single-transaction`. Keep it until the rollout is complete.
2. **Preserve APP_KEY.** Never run `key:generate` in production. Every token is encrypted with it, and a new key makes every stored token unreadable (the `TolerantEncrypted` cast returns null, which looks like "no token").
3. After deploying, `connections:token-health` must show **0 undecryptable** credentials. Locally they all fail, because the local DB came from another key; that is expected locally only.
4. The same report must show 0 cross-workspace links and 0 diverging refresh tokens.
5. Refresh writes the new tokens in one transaction to the asset, its sibling rows and the connection. The probe confirms this per provider.

## Runbook: controlled production validation

Nothing below has been done. Each step needs approval.

1. **Prepare.** Back up the DB and confirm APP_KEY is unchanged (`php artisan tinker --execute="echo substr(hash('sha256', config('app.key')),0,8);"`, compared against the pre-deploy value).
2. **Deploy with the scheduler off.** `TOKEN_REFRESH_SCHEDULED=false`. Run `php artisan migrate` (additive, nullable columns), then `config:cache`.
3. **Health.** Run `php artisan connections:token-health`. It must exit 0.
4. **Meta Pages.** Run `php artisan connections:verify-meta-tokens`, review the table, then `--apply` (in batches with `--limit`).
5. **Test connections.**
   - Connect one internal test account per provider in an internal workspace: X, TikTok Login Kit, TikTok comments, Snapchat, Pinterest, LinkedIn, Google, Threads, Instagram Login, Facebook.
   - Set `TOKEN_REFRESH_PROBE_WORKSPACES` to that workspace.
6. **Real refresh per provider.**
   - Run `php artisan connections:token-probe {id}`.
   - Confirm:
     - the result is `refreshed`;
     - rotation is as expected (X/TikTok/Pinterest yes);
     - the new expiry is plausible;
     - validation after the refresh is `active`.
   - Then exercise the features with the refreshed token: publish a test post (where applicable), load comments, send a test DM to our own account, and open the ads dashboard. Repeat the probe twice to prove the rotated refresh token was persisted.
7. **Failure scenarios (test accounts).**
   - Revoke the app on the provider side, then probe. Expect `needs_reauth`/`revoked`, one notification, and the ad accounts or assets marked invalid.
   - Reconnect. Expect `active`.
8. **Canary.** Set `TOKEN_REFRESH_SCHEDULED=true`, `TOKEN_REFRESH_WORKSPACES=<internal ids>` and `TOKEN_REFRESH_MAX_PER_RUN=5` for 48 h. Watch `failed_jobs`, `refresh_failures` and the "OAuth token refresh" log lines.
9. **Gradual.**
   - Clear the workspace list and keep `TOKEN_REFRESH_PROVIDERS` to one provider at a time, in this order: Threads/Instagram (non-rotating), Google, LinkedIn, Pinterest, X.
   - Raise `MAX_PER_RUN` (10 → 25 → 50) as the error rate allows.
10. **Queue and scheduler checks** throughout:
    - `php artisan schedule:list` shows the refresh entry;
    - a worker is running (`queue:work`, or supervisor status);
    - the `jobs` backlog stays near 0;
    - the cache store is shared by all servers (locks).

## Deployment

The runbook above is the deployment procedure. The full scheduler stays off (`TOKEN_REFRESH_SCHEDULED=false`) until the deployment report is approved.

## Rollback

- **Fastest:** set `TOKEN_REFRESH_SCHEDULED=false` and run `config:cache`. Scheduled refresh stops. On-demand refresh and all features keep working.
- **Narrow:** limit `TOKEN_REFRESH_PROVIDERS` or `TOKEN_REFRESH_WORKSPACES`.
- **Full:**
  1. Revert the commit and redeploy.
  2. Optionally run `php artisan migrate:rollback --step=1`, which drops the 5 new columns.

  Tokens refreshed in the meantime stay valid: they were written to the same columns the old code reads.
  - Page expiries corrected by `verify-meta-tokens` stay null. The old code then treats Pages as non-expiring, which is correct.
  - After a full revert the old Facebook Ads exchange returns.
- **Never** restore an old DB dump over refreshed rotating tokens (X, TikTok, Pinterest) without accepting that those consents will need a reconnect: their old refresh tokens are already consumed.

## Outstanding provider limitations

- The Facebook Ads user token can't be extended server-side: about every 60 days the customer must sign in again, unless the System User path is adopted (see D1).
- LinkedIn refreshes only for apps approved for programmatic refresh tokens. Otherwise the customer reconnects every ~60 days and is warned 7 days ahead.
- TikTok's refresh token ends 180–365 days (as returned) after the original authorization, whatever we do.
- X's and Snapchat's refresh-token lifetimes are not returned by their APIs, so their refresh expiry stays unknown (null).
- Everything is mock-tested only. Nothing has been tested against live providers.
