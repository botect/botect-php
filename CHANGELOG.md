# Changelog

Notable changes to `botect/botect-php` are documented here. This changelog covers the PHP package; see the [Botect platform changelog](https://docs.botect.ai/changelog) for API and platform updates.

## v0.11.2 — 2026-12-30

### Fixed

- Address lists can be stored in a MySQL cache table. Their names were longer than the 191 characters
  Laravel allows, so every refresh failed there. Lists already stored under the old names are
  downloaded again and expire on their own.

## v0.11.1 — 2026-12-25

### Changed

- Checks wait 1,500 ms per attempt by default, up from 350 ms, which could end before Botect answered.
  `checkTimeoutMs` or `BOTECT_CHECK_TIMEOUT_MS` still sets it. If you published `config/botect.php`,
  change its `check_timeout_ms` default too.

### Added

- Laravel logs a warning when a check fails, at most once every five minutes per event and code.

## v0.11.0 — 2026-12-22

### Added

- Synchronous Checks for six events in plain PHP and Laravel, with timestamped request IDs,
  separate recommendations and actions, one bounded transport retry and optional outcome reports.
- Collector 1.9.0 support for marked forms, a private session refresh route and paired submit
  evidence. Rebuild Laravel route and configuration caches when installing Checks.

## v0.10.0 — 2026-12-17

### Changed

- **Plain PHP must name its hosts to forward signed crawler evidence.** `WebBotAuthRequest::capture()` now
  returns `null` when `allowedHosts` is omitted or `null`, instead of forwarding with the request's Host unchecked.
  Pass your site's hosts, e.g. `allowedHosts: ['example.com', 'www.example.com']`. Pages are still recorded.
  Laravel is unchanged: it always passes the APP_URL host or `BOTECT_SIGNED_HOSTS`.

## v0.9.0 — 2026-12-16

### Breaking

- **Admission proof renamed to ticket.** Upgrade to the matching botect-web release and collector 1.8.0 first.
  Replace `Botect\Support\AdmissionProof` with `Botect\Support\AdmissionTicket` and `X-Botect-Proof` with
  `X-Botect-Ticket`. The bootstrap response, probe body and plain PHP admission context use `ticket` instead
  of `proof`. Signed tokens now start with `at1.` and both API calls send `ticket_id` instead of `proof_id`.
  The four `proof_*` retry reasons are now `ticket_missing`, `ticket_mismatch`, `ticket_spent` and `ticket_expired`.

## v0.8.0 — 2026-12-16

### Added

- **Signed crawler evidence.** Laravel forwards supported Web Bot Auth evidence on HTTPS GET page reports, including crowd denials. Plain PHP callers can pass the result of `WebBotAuthRequest::capture()` as the optional `webBotAuth` argument to `recordPage()`. Browser events and local enforcement are unchanged.
- **Page records carry the visitor's user agent.** The Laravel middleware sends the request's `User-Agent` with each page record, so a visitor that never runs the browser script still gets a device, OS and browser in Botect. Botect stores only a hash of it and what it names, never the text. Plain PHP passes it as an optional argument of `recordPage()` (`userAgent:`). Leaving it out sends no user agent as before. Values longer than 1,024 bytes are cut on a character boundary, and a value that is not valid UTF-8 is left out so the page record still goes.
- Laravel limits signed crawler evidence to the APP_URL host by default. Override it with `BOTECT_SIGNED_HOSTS` or pass `allowedHosts` to `WebBotAuthRequest::capture()` in plain PHP.

### Upgrading

- Botect accepts the `user_agent` field from botect-web v0.12.6. An older Botect rejects page records that carry it, so update the SDK only once that release is live.
- SDK v0.8.0 requires botect-web v0.12.13 or later for `web_bot_auth`. Deploy that release first and keep support enabled while upgraded SDKs are sending page reports.

## v0.7.0 — 2026-12-16

### Added

- Protected route admission with signed 60-second proofs, a cacheable first-party collector route with stale-on-error refresh, synchronous probe registration and a Laravel controller guard with observation and capped outage handling. Admission retries once on timeout or transport failure with the same request ID and a default timeout of 350 ms per attempt.

## v0.6.0 — 2026-12-06

### Changed

- **Breaking: farm signatures are controlled by a switch and an action.** `enforcement.farm_signatures.enabled` turns the feature on, and `enforcement.farm_signatures.action` says what happens to a matching page load: `observe`, `challenge` or `block`. `observe` is new, and it is now the default (it was `challenge`): the list is fetched and kept current and `Botect::matchFarmSignature()` answers a match with the action `observe`, but the `botect.enforce` middleware stops no one. It replaces `enforcement.farm_signatures.enforce` from v0.5.1, which is removed. In plain PHP, `Configuration::$farmSignatureAction` accepts `observe` and defaults to it.
- Both settings can come from the environment: `BOTECT_FARM_SIGNATURES_ENABLED` (default `false`; `true`, `(true)`, `1`, `on` and `yes` turn it on, any other value off) and `BOTECT_FARM_SIGNATURES_ACTION` (default `observe`; case and surrounding spaces are ignored, and any other value, including an empty one, fails at boot as before).
- **Server ingest turns itself on in Laravel.** With `BOTECT_SERVER_INGEST_ENABLED` unset, server ingest is on whenever `tracking.enabled` or `enforcement.farm_signatures.enabled` is on, so neither feature needs a second switch. The variable stays as an override: `false` switches off server ingest and both features that need it, and `true` works as before. `true`, `(true)`, `1`, `on` and `yes` turn it on; any other non-empty value, including `null`, turns it off (`no` and `off` used to turn it on). An empty value, which is also what Laravel reads from `empty`, leaves it automatic. Plain PHP is unchanged: `Configuration::$serverIngestEnabled` is still an explicit `true` or `false`.

- With server ingest off, farm signatures are now off everywhere in Laravel: besides not being matched, their list is no longer fetched by the scheduled command, by `Botect::refreshFarmSignatures()` or by a refresh that was already queued.

### Upgrading

- **Check this before you deploy:** if your `config/botect.php` has `tracking.enabled => true` but no `server_ingest_enabled` line (a trimmed or partial file), tracking was dormant and will start with this release, because the missing line now means automatic. Set `BOTECT_SERVER_INGEST_ENABLED=false` first to keep it off. A complete published file has the old line, which still reads as off when the variable is unset, and is not affected.
- A `config/botect.php` published before this release keeps its own values and ignores the new variables. To use them, replace its `server_ingest_enabled`, `farm_signatures.enabled` and `farm_signatures.action` lines with the ones from the packaged file, and remove `farm_signatures.enforce`.
- If you act on farm signatures and your configuration has no `action` line, add `'action' => 'challenge'` (or set `BOTECT_FARM_SIGNATURES_ACTION=challenge`): without it the SDK now observes instead of challenging.
- `'enforce' => false` in a published configuration is still honoured, as `observe`, so upgrading never starts stopping visitors by itself. Replace it with the action when you next edit the file.
- Code that reads `Botect::matchFarmSignature()` can now receive the action `observe` for a match, besides `challenge` and `block`. Stop the visitor only on `challenge` and `block`: the plain PHP example in the README used to test `$decision->action !== 'allow'`, which would refuse an observed match, so update that line if you copied it.

## v0.5.1 — 2026-12-04

### Added

- `enforcement.farm_signatures.enforce` (default `true`). Set it to `false` to keep the farm signature list loaded while the `botect.enforce` middleware stops no one on it. Use it to turn on address lists, or Get verdict, on a site that is still only counting farm signature matches with `Botect::matchFarmSignature()`. Nothing changes unless you set it.

## v0.5.0 — 2026-12-02

### Added

- **Address lists (opt-in, off by default).** The SDK can refuse or challenge, at your own server, every visitor whose address Botect has already listed for your project: block addresses, challenge addresses and farm ranges. Turn it on with `enforcement.address_lists.enabled`; `enforcement.address_lists.block_action` is `block` (default) or `challenge`. The check runs on every request that passes through `botect.enforce`, before Get verdict and farm signatures, and makes no call to Botect.
- Signed-in visitors, visitors whose sign-in state is unknown, trusted addresses, published crawler addresses, and guessed or non-public visitor addresses are never stopped. Missing, expired or unreachable lists allow the request.
- A request stopped by an address list is not reported to Botect: it creates no visitor and uses no credit. It is logged locally as `block_issued`, `challenge_issued` or `challenge_refused` with `source=address_list`.
- `matchAddressList()`, `refreshAddressLists()`, `dispatchAddressListRefresh()`, and the Laravel `botect:refresh-address-lists {--dispatch}` warm-up command.
- Works with the file store and with Laravel's Redis and database caches.
- Requires the Botect API release that serves `GET /v1/address-lists`.
- Upgrade and restart queue and spool workers before enabling it: a worker on v0.4.0 cannot process the new `refresh_address_lists` job.

## v0.4.0 — 2026-11-29

### Changed

- **Breaking: farm signature names.** The v0.2.0 feature that matches a request's headers against the patterns Botect has flagged as bot farms is now called farm signatures throughout. Rename in your code and configuration: `enforcement.local_challenges` to `enforcement.farm_signatures`; `Botect::localChallenge()` to `Botect::matchFarmSignature()`; `LocalChallengeDecision` to `FarmSignatureDecision` (its `shape` property is now `signature`); `ChallengeList` to `FarmSignatureList`; `EnforcementStore` and its implementations to `FarmSignatureStore`; `HeaderShape` to `HeaderSignature`; `refreshChallengeList()` to `refreshFarmSignatures()`; `botect:refresh-challenge-list` to `botect:refresh-farm-signatures`. The log reason `header_shape` is now `farm_signature` and its `shape` field is `signature`. There are no aliases for the old names.
- Requires the Botect API release that serves `GET /v1/farm-signatures` with the `signatures` field. The old `/enforcement/challenge-list` endpoint is no longer called.
- Upgrading with farm signatures already enabled: let pending refresh jobs finish first (queued, delayed, retrying, or in the file spool), then deploy and restart queue workers. The refresh job's operation is now `refresh_farm_signatures`; a job queued under the old name cannot be run by the new version, and a new job cannot be run by an old worker. A list stored by v0.2.0 or v0.3.0 is not read by this version: requests are allowed until the first refresh, usually within minutes.

### Added

- `enforcement.get_verdict` (default `true`). Set it to `false` to match farm signatures without Get verdict: the enforcement middleware then reads no per-visitor verdict and schedules no verdict refresh, for sites that enforce verdicts elsewhere.

## v0.3.0 — 2026-11-28

### Added

- Laravel `tracking.report_only` path patterns report non-GET requests through the existing delivery mode without changing responses, including JSON and errors. They override configured tracking exclusions while preserving internal exclusions and enable switches.
- Report-only requests accept validated `X-Botect-Session` headers to attach browser sessions, with the existing cookie-based fallback. Requires backend support for non-GET reports without beacon expectations.

## v0.2.0 — 2026-11-26

### Added

- Opt-in local header-shape enforcement with customer-selected JavaScript challenge (default) or block, published-crawler CIDR and trusted-address exemptions, and fail-open anonymous HTML navigation eligibility.
- Credential-scoped memory, private-file and Laravel enforcement stores, atomic catalogue reuse, lease-protected lazy refresh, explicit refresh APIs and `botect:refresh-challenge-list {--dispatch}`. No scheduler is registered.
- Signed 120-second challenge tickets, network-bound HttpOnly clearance cookies, replaceable HTML renderer, safe host logging, and framework-independent plain PHP mounting APIs.
- Optional response-limit-aware transports: 1 MiB for challenge-list responses, with existing 256 KiB limits retained elsewhere.

### Changed

- With local opt-in, the default Laravel handler supports session challenges; crowd action never overrides session-verdict policy. Original crowd-denied GETs require local report acceptance and are reported once.
- Upgrade queue/spool consumers and restart workers before enabling local enforcement. New workers preserve v0.1.9 payloads, IDs, creation times and existing operation retry behavior; refresh retries additionally honor the store backoff.

## v0.1.9 — 2026-11-25

### Added

- Accept and preserve score-0 `inconclusive` verdicts, expose `Verdict::inconclusive()`, and cache them across background refreshes and cached reads. `available()` remains false for inconclusive results; unavailable `not_computed` fallbacks remain uncached.

## v0.1.8 — 2026-10-26

### Added

- HTTP 422 delivery failures expose sanitized failing field names in `DeliveryException::$validationFields`, its message, and Laravel's final warning context as `validation_fields`. Response values and validation messages remain private; retryability and log severity are unchanged.
- Forwarded events carry a per-event `relayed_at` captured once on the customer server with microsecond precision, at Laravel ingest-controller entry or plain-PHP forwarding-action entry. Plain PHP may supply an earlier server-captured time through the optional sixth `forwardEvents()` argument, `relayedAt`.

### Changed

- Browser event forwarding accepts `sent_at` and legacy `received_at`, requires equal instants when both are supplied, and forwards only `sent_at`. Both aliases require strict UTC syntax and the inclusive fixed bounds `1970-01-02T00:00:00Z` through `2038-01-18T00:00:00Z`, without a recency window or timestamp clamping.
- Requires the Botect API release that accepts `sent_at` and `relayed_at` (live since 26 Oct 2026); switch the collector to `sent_at` separately after customers upgrade. Restart long-running queue workers during the SDK upgrade. Already serialized v0.1.7 queue/spool payloads remain unchanged, without fabricated relay timestamps. Delivery IDs, retry behavior, and the one-hour delivery lifetime are preserved.

## v0.1.7 — 2026-10-01

### Added

- Laravel can report whether the visitor is authenticated with every tracked page, relayed event batch and verdict request. The default resolver uses `auth()->check()` and can be replaced with a class implementing `LoggedInResolver` or disabled. Plain PHP callers can pass the same nullable state to `page()`, `verdict()` and `lookupVerdict()`.

### Changed

- Page tokens can carry the server-resolved login state, and verdict cache entries now distinguish signed-in, signed-out and unspecified requests.
- Applications using queue delivery must restart long-running queue workers when upgrading so old workers do not process state-aware verdict refreshes as legacy requests.

## v0.1.6 — 2026-09-16

### Changed

- A background delivery that fails in a way worth retrying (a timeout, a 5xx, a rate limit) is now released back to the queue with backoff instead of throwing, so queue workers no longer report every attempt to your error tracker. A routine Botect deploy used to produce a burst of "transport or response failure" reports for deliveries that then succeeded. Only a delivery that finally fails, after its last attempt or on a permanent error, is logged, once, by `DeliverJob::failed()` with its reason, age and attempt count. Calling `DeliverJob::handle()` outside a queue still throws retryable failures, as before.

## v0.1.5 — 2026-09-16

### Added

- `botect.client_ip` (`BOTECT_CLIENT_IP`) decides which address is reported as the visitor's with page hits and forwarded events. The default, `auto`, uses the request address when it is public and otherwise guesses from the headers common edges set, marking the result inferred (Botect keeps inferred addresses for diagnostics only and never uses them as evidence); `request`, `cloudflare`, `header:<Name>` or a class implementing `Botect\Laravel\Contracts\ClientIpResolver` make the choice explicit. Deliveries now carry `observed_ip_source` and `observed_ip_inferred` alongside `observed_ip`, and `auto` logs one warning when it has to guess.
- `Botect\ClientIp`, accepted by `recordPage()` and `forwardEvents()` alongside a plain string.

### Changed

- The SDK never reports a private or reserved address. Behind an untrusted proxy, v0.1.4 sent the proxy's own address (a Swarm overlay address, in the case that prompted this), which made every visitor look like one.
- A delivery that has waited longer than the ingest window is dropped with a message saying it expired and how old it was, instead of the generic transport failure.
- `DeliverJob::failed()` now logs the exception class, message, HTTP status, retryability and the delivery's age, so a failed delivery in your error tracker says why.

## v0.1.4 — 2026-09-14

### Added

- Page and event deliveries now carry the visitor's address as observed by your server (`observed_ip`), so Botect can attribute enforcement evidence to the network a request actually came from rather than to the address the session was first minted on. The Laravel middleware and ingest controller supply it from `$request->ip()` automatically; plain-PHP callers pass it as the new optional last argument to `recordPage()` and `forwardEvents()`. Addresses are validated and canonicalised before sending, and a value injected into the browser payload is rejected. Because the value comes from `$request->ip()`, your application's trusted-proxy configuration must be correct when it runs behind a CDN or load balancer, or every visitor will be reported as the proxy.

## v0.1.3 — 2026-09-11

### Changed

- `DeliveryException` now keeps the underlying transport or decoding error as its previous exception and appends that error's message, with session tokens redacted, to its own. A connect timeout, a read timeout, a DNS failure and a malformed response used to all report as "Botect transport or response failure."; error trackers now show which one it was.

## v0.1.2 — 2026-09-11

### Added

- Separate timeouts for background deliveries: `deliveryConnectTimeoutMs` / `deliveryTimeoutMs` in plain PHP and `botect.delivery_connect_timeout_ms` / `botect.delivery_timeout_ms` (`BOTECT_DELIVERY_CONNECT_TIMEOUT_MS` / `BOTECT_DELIVERY_TIMEOUT_MS`) in Laravel, defaulting to 1,000 ms and 5,000 ms. Queue and spool deliveries run where nothing waits on them, and the previous 1,000 ms limit turned a slow Botect response into a retry and an error report. Immediate lookups keep the short lookup timeouts; deferred delivery keeps them too, because it holds a PHP-FPM worker after the response.
- `TimeoutAwareTransport`, an optional contract for custom transports that want the delivery limits. Transports implementing only `HttpTransport` keep working unchanged.

### Changed

- The lookup timeouts can be set from the environment in Laravel (`BOTECT_CONNECT_TIMEOUT_MS`, `BOTECT_TIMEOUT_MS`); the published configuration previously hardcoded them.

## v0.1.1 — 2026-09-10

### Added

- `forwardEvents()` accepts the visitor's signed session cookie as a fourth argument and throws `SessionMismatchException` when the page token names another session. The Laravel ingest endpoint reads the cookie (encrypted or plain), answers HTTP 409 instead of attributing the batch, and logs one warning per page token with the page id and referring path. Missing or unverifiable cookies are accepted as before. Requires a collector that sends same-origin credentials; older cached collectors keep the previous behavior.
- `tracking.scope` in the Laravel configuration. `web` (the default) adds tracking to every route in the `web` middleware group, as before; `manual` tracks only routes that carry the `botect.track` middleware, so a site that caches most of its pages can track just the routes that are never cached.

### Changed

- The README now states at the start of the server-tracking section that tracked pages must not be served from a CDN or full-page cache, and what goes wrong when they are. It also describes the 409 rejection above.
- The Laravel ingest endpoint's 422 response now carries `Cache-Control: no-store` like its other responses.

### Fixed

- Server tracking now stays registered when another package changes the HTTP kernel's middleware after the SDK boots. Laravel Sanctum does this during its own boot, which previously removed tracking from the `web` group without an error: pages received no collector, no session cookie, and no server page observations. Applications that added `TrackPage` to their own `web` group as a workaround can keep it; the middleware is not registered twice.

## v0.1.0 — 2026-09-09

Initial public SDK release.

### Changed

- Laravel queue delivery inherits the application's default connection and its configured default queue. `BOTECT_QUEUE_CONNECTION` and `BOTECT_QUEUE` remain optional overrides.

- Default delivery is now `deferred` in plain PHP and Laravel. Requests are buffered in memory and attempted once after response completion on PHP-FPM, without a worker, persistent spool, or retries.
- Plain PHP `Botect::create()` no longer requires a storage directory. Select `delivery: 'spool'` explicitly to retain the previous file-spool behavior; supplying a directory alone enables file verdict caching.
- Laravel buffers are scoped to the request and drained through the application-termination hook. File-spool and asynchronous queue delivery remain opt-in.

### Added

- Explicit `lookupVerdict()` for immediate, timeout-bounded verdict reads, separate from cached `verdict()` reads and deferred refreshes.
- Bounded deferred buffering, duplicate suppression, a drain budget, and `sendPending()` for custom plain PHP request lifecycles.
- Lifecycle tests for failure handling, repeated Laravel requests, non-FPM shutdown behavior, and actual PHP-FPM response completion.

- Framework-independent PHP client supporting PHP 8.3 and later, with an optional Laravel 12 and 13 integration in the same Composer package.
- Browser collector rendering with project site keys, configurable API and collector URLs, and support for Content Security Policy nonces.
- Typed session verdicts, local verdict caching, and background refreshes. Unavailable verdict evidence defaults to allowing the request.
- Queued logged-in session assertions that invalidate the local verdict cache without sending application user IDs or email addresses.
- Optional server page observations, signed page tokens and session cookies, and browser event forwarding through an application's local ingest endpoint.
- File-based delivery spool with bounded capacity, duplicate suppression, retries, and an explicit CLI/worker flush entry point.
- Laravel service-provider discovery, publishable configuration, dependency injection, a facade, and the `@botect` Blade directive.
- Laravel asynchronous queue delivery and the `botect:flush` command for file-spool delivery.
- Optional Laravel page-tracking middleware with collector injection and private, non-cacheable HTML responses.
- Optional Laravel verdict enforcement, with default block and delay responses and a configurable verdict handler for application-specific behavior.
- Extensible HTTP transport, dispatcher, and verdict-cache contracts, plus testing fakes.
- Plain PHP, worker, and Laravel examples; a [README](README.md) with installation, setup, configuration, and documentation links.
- Unit and Laravel integration tests, a standalone framework-independence check, and a CI matrix for PHP 8.3–8.5 and Laravel 12–13, excluding Laravel 13 on PHP 8.3.

### Availability

- The `v0.1.0` release is available from GitHub. Packagist publication is pending.
- Server ingest, page tracking, and enforcement are disabled by default. Server-ingest features require a compatible Botect backend with those endpoints enabled.
- Only spool and queue delivery require a worker. On non-FPM hosts, the default shutdown fallback may delay the response. The default plain PHP verdict cache is request-local; use immediate lookups or configure a persistent cache for evidence across requests.
