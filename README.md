# Botect PHP SDK

The official PHP SDK for [Botect](https://www.botect.ai), a bot-detection platform that scores visitor sessions and helps your application decide how to handle automated traffic.

Use the same package in **plain PHP** or **Laravel**. The core works without a framework; Laravel adds automatic service discovery, a facade, Blade integration, middleware, configuration publishing, and queue support.

[Documentation](https://docs.botect.ai) · [Changelog](CHANGELOG.md) · [Quickstart](https://docs.botect.ai/quickstart) · [Authentication](https://docs.botect.ai/authentication) · [Report an issue](https://github.com/botect/botect-php/issues)

## Choose a delivery mode

**Start with `deferred` (the default).** It needs no queue worker, cron job, or delivery files. Choose `spool` or `queue` when you want persistent delivery with retries.

These are the exact supported configuration values:

| Value | Plain PHP | Laravel | How it sends | Required setup | Retries |
| --- | --- | --- | --- | --- | --- |
| **`deferred`** — default | Yes | Yes | Buffers in memory and sends after the response on PHP-FPM | None; PHP-FPM recommended | No; one attempt |
| **`spool`** | Yes | Yes | Saves deliveries to files for a background process to send | Private writable directory and a cron job or flush worker | Yes; bounded retries |
| **`queue`** | No built-in driver | Yes | Dispatches deliveries to Laravel's asynchronous queue | Configured queue connection and running queue worker | Yes; bounded retries |

**Where to set it:**

| Environment | Configuration location | Example |
| --- | --- | --- |
| Plain PHP | `delivery` argument of `Botect::create()` | `Botect::create($configuration, delivery: 'deferred')` |
| Laravel | `BOTECT_DELIVERY` in `.env`, mapped to `botect.delivery` | `BOTECT_DELIVERY=deferred` |

For plain PHP `spool` mode, also pass `storageDirectory`. In Laravel, `BOTECT_DELIVERY=queue` inherits the application's default connection and that connection's default queue from `config/queue.php`. Leave `BOTECT_QUEUE_CONNECTION` and `BOTECT_QUEUE` unset unless you want to override them. The synchronous `sync` connection is not supported.

On hosts without PHP-FPM's `fastcgi_finish_request()`, `deferred` falls back to shutdown processing and **may delay the browser response**. Even on PHP-FPM, sending still occupies a PHP worker briefly. Buffered deliveries are not persisted in this mode.

This setting controls server deliveries and cached-verdict refreshes. Browser events sent directly to Botect bypass it; `lookupVerdict()` always makes an immediate request and waits for a response.

**Setup guides:** [Plain PHP](#plain-php-quickstart) · [Laravel](#laravel-quickstart) · [Configuration reference](#configuration-reference)

## What the SDK does

- Renders the Botect browser collector with your project's site key.
- [Checks form submissions](#checks-for-forms) synchronously and reports optional outcomes.
- Reads cached session verdicts and schedules background refreshes.
- Queues assertions that a visitor has authenticated in your application.
- Supports optional server page tracking and forwarding browser events through your application.
- Sends server requests after the browser response by default, with optional file-spool and Laravel queue delivery.
- Allows requests when verdict evidence is unavailable. Enforcement is opt-in.

The browser collector gathers signals; Botect's API computes scores. This package integrates those capabilities into your PHP application. It does not implement the scoring engine or wrap every Botect management API.

## Requirements

| Environment | Requirements |
| --- | --- |
| Plain PHP | PHP 8.3+, JSON, and cURL for the default HTTP transport |
| Laravel | Laravel 12 with PHP 8.3+, or Laravel 13 with PHP 8.4+ |

Enable scoring for a project in Botect to obtain its **site key** (`pk_…`) and **private key** (`sk_…`). The site key can appear in browser markup. Keep the private key on your server; it is required for verdicts, logged-in assertions, and server ingest. An account API token is a different credential—see [Authentication](https://docs.botect.ai/authentication).

## Installation

The package is currently available from GitHub as a development version. Until it is published to Packagist, add the repository to your application's Composer configuration:

```bash
composer config repositories.botect vcs https://github.com/botect/botect-php.git
composer require botect/botect-php:dev-main
```

Commit your application's `composer.lock` to keep deployments on the same revision. Laravel support is included in this package; no separate Laravel package is needed.

## Plain PHP quickstart

### 1. Configure the client

Create `botect.php` in your application root, outside the public directory:

```php
<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use Botect\Botect;
use Botect\Configuration;

return Botect::create(
    new Configuration(
        siteKey: (string) getenv('BOTECT_SITE_KEY'),
        privateKey: getenv('BOTECT_PRIVATE_KEY') ?: null,
    ),
);
```

Provide the environment variables through your application's environment or existing configuration loader. The SDK does not load `.env` files itself. The default delivery mode does not require a storage directory or background worker.

### 2. Add the browser collector

In your page template, render the collector once, before `</head>` or `</body>`:

```php
<?php $botect = require dirname(__DIR__).'/botect.php'; ?>
<!doctype html>
<html>
<head>
    <title>My application</title>
    <?= $botect->collector() ?>
</head>
<body>
    <!-- Your page content -->
</body>
</html>
```

By default, the collector loads from `https://cdn.botect.ai/v1/sdk.js` and sends browser events directly to `https://api.botect.ai/v1/events`.

For a Content Security Policy nonce, use `$botect->collector(cspNonce: $nonce)`. Your policy must also permit the collector's script source and event destination.

### 3. Let the SDK send after the response

This quickstart uses [`deferred`](#choose-a-delivery-mode). No additional worker setup is needed. When you call `loggedIn()`, `recordPage()`, or `forwardEvents()`, the SDK buffers the delivery in memory. At the end of the request, it releases an active PHP session lock and calls `fastcgi_finish_request()` when available, then attempts each buffered delivery once.

On PHP-FPM, the browser receives the completed response before delivery starts. The PHP worker remains occupied briefly while sending. Failed deliveries are discarded: this mode does not persist or retry them, and a killed process can lose pending deliveries.

On hosts without `fastcgi_finish_request()`, the fallback runs during PHP shutdown and **may delay the browser response**. In long-running plain PHP processes, call `$botect->sendPending()` at the end of each request or unit of work, after your host has sent its response. PHP shutdown happens only when the process exits.

The buffer accepts up to 10 distinct deliveries and 1 MiB of serialized data per drain. A 1,000 ms budget is checked between attempts; an attempt already in progress can run until its configured HTTP timeout. Remaining deliveries are discarded when the budget is exhausted. Calls return `false` if a delivery cannot fit in the buffer.

### Optional: file-spool delivery

For persistence and retries, opt into the existing file-spool mode:

```php
$botect = Botect::create(
    new Configuration(
        siteKey: (string) getenv('BOTECT_SITE_KEY'),
        privateKey: getenv('BOTECT_PRIVATE_KEY') ?: null,
    ),
    storageDirectory: __DIR__.'/var/botect',
    delivery: 'spool',
);
```

Keep that directory outside the public web root. The web application and worker must use the same configuration and storage directory. Run `$botect->flush(limit: 100)` from a CLI worker or cron; see the [worker example](examples/worker.php). Never flush the file spool during a visitor's request. Browser events sent directly to Botect do not use either delivery buffer.

## Laravel quickstart

### 1. Publish configuration

Laravel discovers the service provider automatically:

```bash
php artisan vendor:publish --tag=botect-config
```

Set your project's keys in `.env`:

```dotenv
BOTECT_SITE_KEY=pk_your_site_key
BOTECT_PRIVATE_KEY=sk_your_private_key
```

The complete configuration is in [`config/botect.php`](config/botect.php). Tracking and enforcement are disabled by default.

### 2. Add the collector to Blade

Place the directive once in your layout:

```blade
<head>
    @botect
</head>
```

For a CSP nonce, use `@botect($nonce)`.

The client is also available through the container as `Botect\Botect` and through the `Botect\Laravel\Facades\Botect` facade.

### 3. Set up your chosen delivery mode

Use the [delivery-mode table](#choose-a-delivery-mode) to choose a value for `BOTECT_DELIVERY`. The setup for each mode follows.

**Deferred (default):** nothing else to configure. Laravel drains the in-memory delivery buffer through its application-termination hook after the response is sent. No Laravel queue connection or worker is required. The same best-effort limits and non-FPM caveat described above apply.

```dotenv
BOTECT_DELIVERY=deferred
```

**File spool:** set `BOTECT_DELIVERY=spool`, add this to `routes/console.php`, and run your application's Laravel scheduler:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('botect:flush --limit=100')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();
```

Spool files are stored under `storage/app/private/botect`, separated by project and API URL. Each local spool needs a worker that can access it. Schedule more frequent flushing if you need prompt verdict refreshes.

**Asynchronous queue:** use your application's existing Laravel queue setup by setting just:

```dotenv
BOTECT_DELIVERY=queue
```

The SDK uses `queue.default` (normally configured by Laravel's `QUEUE_CONNECTION`) and the default queue configured for that connection in `config/queue.php`. Your existing workers process Botect jobs alongside application jobs; no separate Botect queue or worker is required. Those workers must consume the selected connection's default queue.

The `sync` driver is not supported for queue delivery; use `deferred` when you do not have an asynchronous queue worker. With queue delivery, use your existing worker instead of `botect:flush`.

#### Optional queue customization

Set these only if you deliberately want different routing for Botect jobs:

| Optional environment variable | Purpose | When unset |
| --- | --- | --- |
| `BOTECT_QUEUE_CONNECTION` | Select a different configured Laravel connection | Uses `queue.default` |
| `BOTECT_QUEUE` | Select a different queue on that connection | Uses the connection's configured default queue |

For example, to use an existing Redis connection with a dedicated queue:

```dotenv
BOTECT_QUEUE_CONNECTION=redis
BOTECT_QUEUE=botect
```

Both overrides are independent. If you set either, make sure a worker consumes the selected connection and queue.

Laravel verdicts use your configured cache store. Web processes and queue workers must share that cache for background refreshes to be useful; set `BOTECT_CACHE_STORE` when needed.

## Checks for forms

Use a Check just before you attempt a sign-up, login, order, password reset, profile
change or custom action. Your server chooses the event and decides how to verify
or refuse a visitor. Keep your normal validation, authentication, CSRF protection
and duplicate submission safeguards.

Use HTTPS, both project keys, a subscribed project with scoring enabled and collector
1.9.0. In the dashboard start each event in **Observe**. Review its recommendations
before switching that event to **Enforce**. Off skips evaluation. The protected-route
settings have no effect on Checks.

### Laravel

1. Follow the [Laravel quickstart](#laravel-quickstart). Set `BOTECT_CLIENT_IP` to
   `request` with Laravel's trusted proxies configured, or select a header your edge
   always overwrites. All requests need the same real visitor address. The guard
   rejects inferred addresses.
2. Send these paths through Laravel. Rebuild route and config caches after installing
   or changing paths. Allow the collector cache to vary by query string.

   | Request | Purpose | Path setting |
   | --- | --- | --- |
   | GET `/_botect/sdk.js?checks=1.9.0` | Local collector with form support | `botect.collector_path` |
   | GET `/_botect/check-bootstrap` | Fresh signed ticket for this session | `botect.check_bootstrap_path` |
   | POST `/_botect/probe` | Verify and register browser evidence | `botect.probe_path` |

3. In the web middleware group, return the form page with
   `Cache-Control: private, no-store`. Bypass CDN and full-page caches for it and the
   bootstrap. Replace the ordinary collector or `@botect` directive on that page
   with this single tag, even if there are multiple forms.

```blade
{!! app(\Botect\Laravel\CheckGuard::class)->collector() !!}
<form action="/register" method="post" data-botect-check="signup">
    @csrf
    <input type="email" name="email" required>
    <button type="submit">Sign up</button>
</form>
```

4. In your POST handler, after validating the operation, use its server-side request
   ID as described below. The guard verifies the signed cookie, ticket, session,
   age and IP. Missing or invalid proof goes to Botect as two null fields.

```php
use Botect\Laravel\CheckGuard;
use Botect\Laravel\Facades\Botect;

$result = app(CheckGuard::class)->check('signup', $requestId, email: $validated['email']);
// Botect::check(...) on the Laravel facade calls the same guard.
if ($result->action === 'refuse') {
    abort(403);
}
if ($result->action === 'challenge') {
    return $this->requireVerification(); // Your verification screen.
}
// Continue your registration flow. Report only after an attempt finishes.
```

### Plain PHP

1. Create `botect.php` from the [plain PHP quickstart](#plain-php-quickstart).
   Save [checks.php](examples/checks.php) beside it. Set `APP_ORIGIN` to your exact
   origin, for example https://shop.example.org without a trailing slash. The example
   uses `REMOTE_ADDR` for direct connections. Behind a proxy, configure the web server
   to restore the real visitor address only from trusted proxies.
2. Serve the 1.9.0 collector from your configured collector URL as a static copy
   at `/_botect/sdk.js`. Route GET `/_botect/check-bootstrap` and POST `/_botect/probe`
   to checks.php, preserving the path. The example refreshes the signed cookie,
   checks the origin, validates the probe and sends it over the private API.
3. Include checks.php before any output on the form page. Keep this page and
   bootstrap out of shared caches. Use one tag and the same form markup as above
   with your own CSRF field in place of `@csrf`.

```php
require __DIR__.'/checks.php';
$fresh = $bootstrap();
echo $fresh === null ? $botect->collector() : $botect->checkCollector($fresh);
```

4. In your POST handler include the same file. After local validation and CSRF
   checks, verify proof against the current signed cookie and trusted address.
   Only the verified ticket ID goes to Botect.

```php
require __DIR__.'/checks.php';
$session = $_POST['botect_session'] ?? null;
$signed = $_POST['botect_ticket'] ?? null;
$ticket = is_string($session) && is_string($signed)
    ? \Botect\Support\AdmissionTicket::verify($config, $session, $signed, $cookie, $client)
    : null;
$result = $botect->check('signup', $requestId, $ticket ? $session : null,
    $ticket?->id, $client?->ip ?? '', email: $validated['email']);
if ($result->action === 'refuse') {
    http_response_code(403);
    exit;
}
if ($result->action === 'challenge') {
    require __DIR__.'/verify.php'; // Your verification screen.
    exit;
}
// Continue registration.
```

### Choose one event per operation

Match the form's `data-botect-check` to the event chosen in your server code.
These are separate examples using the Laravel guard. In plain PHP insert the
verified session, ticket ID and visitor IP after `$requestId` as shown above.

```php
$guard = app(\Botect\Laravel\CheckGuard::class);
$guard->check('signup', $requestId, email: $email);
$guard->check('login', $requestId, email: $email);
$guard->check('order', $requestId, emailDomain: $domain);
$guard->check('password_reset', $requestId, email: $email);
$guard->check('profile_update', $requestId, email: $verifiedAccountEmail, emailVerified: true);
$guard->check('custom', $requestId, customName: 'support_ticket');
```

Use `data-botect-check="custom" data-botect-check-name="support_ticket"` on the
last form. Choose a stable lowercase name starting with a letter, up to 48 letters,
digits, underscores or hyphens. The six event names are reserved.

Send a full address, just its domain, or neither. Domain-only checks omit mailbox,
alias and role evidence. Set `emailVerified` only when your server has independently
verified control of that full address. Email and domain allow entries require this
assertion. Keep addresses out of logs, traces, caches and jobs, including in any
custom HTTP transport. Mark its body parameter with `#[\SensitiveParameter]`.
The SDK sends Checks synchronously and skips Laravel HTTP recording and event
listeners for evaluations. Never send passwords or payment details.

The collector gets fresh proof on each marked same-origin form POST. For a custom
submit handler prevent native submission, await `window.Botect.prepareCheck(form)`,
then send its `session_token` as `botect_session` and ticket as `botect_ticket` to your
server. If preparation fails, submit without proof. Keep the original signed ticket
on your own origin. In plain PHP the optional `headerNames` argument accepts only
ordered, distinct, allowed lowercase header names from the original form-page GET.
Omit it when unavailable. Never forward POST headers or values.

### IDs, retries and outcomes

Generate an ID **once** when your server creates a validated operation. Bind it
atomically to that operation in your application before the first request. On
duplicate submissions load the existing ID and deduplicate the business action.
Never accept the ID from the browser or share it between accounts, orders or attempts.

```php
$requestId = \Botect\Support\CheckRequestId::generate(); // Only for a new operation.
```

The first 12 of 32 lowercase hex digits encode Unix milliseconds. A lowercase UUIDv7
without dashes works too. The fixture ID `01a29797d4007a43a5cb2b13ceb41fea` is an
example only. Synchronize your clock. Unseen IDs expire after 24 hours and may be
at most five minutes ahead.

- Follow **action** even if available is false. **decision** is the recommendation.
  Observe can recommend refusal while allowing the operation. Enforce can challenge
  on `PROOF_REQUIRED` with a null decision. Only after that explicit code may you
  prepare fresh proof once and resubmit the same operation with its original ID.
- Each attempt has its own 1,500 ms timeout, so a form waits at most about 3 seconds. Change it with
  `checkTimeoutMs` or `BOTECT_CHECK_TIMEOUT_MS`. A transport failure gets at most one
  immediate retry with identical bytes. Throttling, quota exhaustion, outages and
  malformed answers return `available=false` and `action=allow`. Check code for
  `UNAUTHENTICATED`, `NO_ACTIVE_SUBSCRIPTION`, `INVALID_CLIENT_IP`, `INVALID_PAYLOAD`,
  `UNKNOWN_CHECK_EVENT`, `REQUEST_CONFLICT` or `REQUEST_EXPIRED` and fix the integration.
- A failed check lets the action through, so watch for failures. Laravel logs the warning
  `Botect check failed, so the action was allowed without one.` with the event, code and
  duration, at most once every five minutes per event and code. It never includes visitor
  details. In plain PHP, log `$result->code` yourself when `available` is false.
- If `commitment` is `unknown`, `checksUsed` is null. Botect may already have completed
  the operation. Recover only by replaying the original check with the same inputs,
  including the original verified ticket ID, even after the 60-second ticket expires.
  Use the core check method with the original trusted inputs from your authorized
  operation context. Never mint a replacement ticket or ID for a lost response.
  If you cannot reproduce the request, keep the unavailable result.
- A completed evaluation uses one Check, including in Observe or on refusal.
  Replays return the original `checksUsed` without charging again. Off, trusted and
  customer allow bypasses, missing proof, quota failures and outcome reports are free.
  Inspect reason, points, `challengeAt` and the ordered signals for an explanation.

Optionally report the actual result of an attempted action within 24 hours of the
completed Check. Skip refusals, pending challenges and abandoned actions. A failed
login means authentication was attempted and failed. Send one status per ID.
Identical retries return the original acknowledgement. Changing status conflicts.

```php
if ($result->checksUsed === 1 && is_bool($succeeded)) {
    $status = $succeeded ? 'succeeded' : 'failed';
    $ack = $botect->reportCheckOutcome($requestId, $status); // Plain PHP
    // In Laravel use $ack = \Botect\Laravel\Facades\Botect::reportCheckOutcome($requestId, $status);
}
```

Success includes status, `reported_at`, `request_id`, event, `custom_name` and `checks_used=0`.
On failure inspect the acknowledgement's code. An outcome never changes the original
decision. Failed login and password reset reports can inform later Checks.

## Protected routes in Laravel

For a paid operation, check for a fresh verified browser probe immediately before the work.
Use a subscribed project with scoring enabled, both keys, synchronized clocks and HTTPS.
Configure `botect.client_ip` for your trusted proxy on all three requests. Inferred addresses
are rejected. Keep the bootstrap and paid routes in the same cookie encryption middleware group.

```php
use Botect\Laravel\AdmissionGuard;
use Illuminate\Support\Facades\Route;

// In routes/web.php, bypass the CDN and response caches for this endpoint.
Route::get('/browser-session', fn (AdmissionGuard $guard) => $guard->bootstrap());

// In the paid controller, after local checks and before any side effects.
$result = app(AdmissionGuard::class)->check('lyrics');
if (! $result->allowed) {
    return match ($result->admission->decision) {
        'retry' => response()->json(['reason' => 'botect_pending', 'retry_after_ms' => $result->admission->retryAfterMs], 409),
        'deny' => response()->json(['reason' => 'botect_denied'], 403),
        default => response()->json(['reason' => 'botect_unavailable'], 503),
    };
}
```

The SDK serves `GET /_botect/sdk.js` (`botect.collector`) as public, cacheable JavaScript.
Route this path through Laravel even when your web server handles other JavaScript as static files.
The SDK refreshes from `collector_url` on demand after `botect.collector_ttl` seconds
(`BOTECT_COLLECTOR_TTL`, default 3600). Use a shared lock-capable `botect.cache_store`.
During refresh or an upstream outage it serves the last good copy. Without a copy it returns
an uncached 503 if it cannot fetch one.

On protected pages replace `@botect` with `{!! \Botect\Laravel\Facades\Botect::collectorTemplate() !!}`
and exclude cached pages from tracking. The template holds no visitor data. Ordinary events
still go to the public ingest API. The SDK registers `POST /_botect/probe` (`botect.probe`)
independently of server ingest. Rebuild cached routes after changing `botect.probe_path`
(`BOTECT_PROBE_PATH`) or `botect.collector_path` (`BOTECT_COLLECTOR_PATH`).

Fetch `/browser-session` with same-origin cookies and `cache: 'no-store'`. Check for HTTP 200
and keep the returned `session_token` and `ticket` in memory. Collector 1.8.0 sends both fields
alongside `probe` to the local probe endpoint. Use the matching botect-web release.
Before inserting the collector, set the bootstrap on a fresh script.

```js
async function startCollector(bootstrap) {
    const template = document.getElementById('botect-collector');
    const script = document.createElement('script');
    for (const attr of template.content.querySelector('script').attributes) {
        script.setAttribute(attr.name, attr.value);
    }
    script.dataset.bootstrap = JSON.stringify(bootstrap);
    await new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('Collector load timeout')), 3000);
        script.onload = () => { clearTimeout(timer); resolve(); };
        script.onerror = () => { clearTimeout(timer); reject(new Error('Collector load failed')); };
        document.head.append(script);
    });
    return window.Botect.ready();
}
```

Send the resolved token in `X-Botect-Session` and the matching ticket in `X-Botect-Ticket`.
On load or readiness failure or a pending response, offer one tap to fetch fresh bootstrap
and await `window.Botect.ready(fresh)` (load the script if missing), then show an actionable
error if that fails. Tickets last 60 seconds and authorize one logical request. Deduplicate
the paid operation in your application. Each admission call generates a fresh request ID.

`botect.protected_routes.action` (`BOTECT_PROTECT_ACTION`) defaults to `observe`. The guard
logs `botect.admission` including the decision, request ID and `unavailable_allow`, and always
permits the operation in observe mode. In `enforce`, missing evidence always retries.
`on_unavailable` (`BOTECT_PROTECT_ON_UNAVAILABLE`, default `allow`) permits outages only up
to `hourly_allow_cap` (`BOTECT_PROTECT_HOURLY_ALLOW_CAP`, default **0**) per project per UTC
hour across routes. Set a positive cap and use a shared lock-capable `botect.cache_store`
such as Redis. Cache or lock failure denies fallback. Set `on_unavailable` to `deny` to refuse all outages.

For a raw decision, use `Botect::admit($token, 'lyrics')` via the Laravel facade.
It reads both headers, the signed cookie, IP and login state from the current request.
The result exposes `decision` (`admit`, `deny`, `retry`, `unavailable`), `reason`, `retryAfterMs`
and `requestId`. Decisions are uncached. Only timeouts and transport failures trigger one retry
with the same body and request ID. `botect.admission_timeout_ms` (`BOTECT_ADMISSION_TIMEOUT_MS`)
defaults to 350 ms per attempt, independently of verdicts.
In plain PHP supply the signed `cookie`, `ticket`, trusted `client_ip` (`ClientIp`) and server
`logged_in` boolean as the third argument. Custom transports need `TimeoutAwareTransport`
to apply per-call limits.

## Reading verdicts

Verdicts have three states:

- **Unavailable (`not_computed`)**: the visitor was never scored, or evidence is unavailable (including the SDK fallback). `available()` and `inconclusive()` are both false.
- **Inconclusive (`inconclusive`)**: the visitor was scored without reaching a verdict. `inconclusive()` is true and `available()` is false. Its score is 0 and must not be compared against a threshold.
- **Decisive or verified**: `available()` is true. Verified identities can have score 0.

Use `action` for enforcement, rather than comparing `score` against a threshold. An inconclusive response preserves the API's action, detection IDs, and reason, and is cached like a decisive verdict. The unavailable fallback is never cached.

A verdict needs a response from Botect, so the SDK provides two explicit choices.

### Immediate lookup

Use `lookupVerdict()` when you need evidence for the current request:

```php
$verdict = $botect->lookupVerdict($sessionToken, ['path' => '/checkout']);

$action = $verdict->action; // Use this for enforcement.
$reason = $verdict->reason;

if ($verdict->available()) {
    $score = $verdict->score;
}
```

In Laravel:

```php
use Botect\Laravel\Facades\Botect;

$verdict = Botect::lookupVerdict($sessionToken);
```

This method makes one immediate HTTP request and waits up to the lookup timeout (1,000 ms by default). It does not retry or buffer a refresh. Invalid input, a missing private key, network failures, and unavailable evidence return an allow verdict.

### Cached lookup

`$botect->verdict($sessionToken)` reads cached evidence without making an inline HTTP request. On a miss, it schedules a refresh through your chosen delivery driver and returns `action: allow`, `verdict: not_computed`, and `score: 0`. Cached verdicts expire after 10 seconds by default.

**The default plain PHP cache exists only for the current request.** A refresh after the response cannot benefit the next request unless you configure a persistent cache. Use `lookupVerdict()` for the simplest plain PHP integration. For cached lookups, pass a private `storageDirectory` to `Botect::create()` to enable the file verdict cache without changing the delivery mode, or supply your own `VerdictCache` implementation through the `cache` argument. For the optional file verdict cache, periodically call `$botect->pruneVerdictCache()` from CLI to remove expired files; spool `flush()` already does this. No cache maintenance is needed for the default request-local cache. Laravel uses its configured cache store automatically.

Both lookup methods accept the context keys `path`, `ip`, `country`, and `ua`; values must be strings. Cached lookups use separate entries for different contexts.

In direct browser mode, the collector's session token lives in browser local storage. Your application must explicitly pass that token to its server when using verdicts or logged-in assertions; the SDK does not discover it from a PHP session. With server tracking enabled, use the signed session cookie described below.

See [Verdict API](https://docs.botect.ai/endpoints/verdict) and [Score bands](https://docs.botect.ai/score-bands) for response fields and scoring behavior.

## Marking a visitor as logged in

With Laravel server tracking, the SDK reports `auth()->check()` automatically on
each tracked page. That boolean is captured when the page is rendered, signed
into its page token, and reused for the page report and every collector batch
relayed for that page. Verdict enforcement resolves the current request's state
separately. Browser payloads cannot supply or override this value.

To use another guard or application-specific rule, name a class implementing
`Botect\Laravel\Contracts\LoggedInResolver` in
`botect.logged_in.resolver`. Its `loggedIn(Request $request): ?bool` method may
return `null` to omit the state for a request. Set the configured resolver to
`null` to turn automatic reporting off entirely.

Plain PHP integrations pass the state explicitly. Null means "do not say" and
is omitted from the request:

```php
$page = $botect->page($sessionCookie, loggedIn: $isLoggedIn);
$cached = $botect->verdict($sessionToken, loggedIn: $isLoggedIn);
$immediate = $botect->lookupVerdict($sessionToken, loggedIn: $isLoggedIn);
```

Applications without server tracking can continue scheduling a one-off
assertion after authentication:

```php
$queued = $botect->loggedIn($sessionToken);
```

Or with the Laravel facade:

```php
use Botect\Laravel\Facades\Botect;

$queued = Botect::loggedIn($sessionToken);
```

A `true` result means the configured dispatcher accepted the assertion, not that Botect has accepted it yet. The default mode sends it after the response; spool and queue modes use their workers. The SDK invalidates the local verdict cache for that session and sends no application user ID or email address with the assertion.

When upgrading the SDK in an application that uses queue delivery, restart all
long-running queue workers (`php artisan queue:restart`, terminate Horizon, or
replace worker containers) before new web processes enqueue work. A v0.1.6
worker does not understand the per-request verdict state and could cache one
legacy answer under a v0.1.7 state-specific key until the verdict TTL expires
(10 seconds by default).

See [Logged-in visitors](https://docs.botect.ai/logged-in-visitors) for how assertions interact with your rules.

## Optional server tracking

Server tracking records page observations and routes browser events through an endpoint on your application. Enable it only when your Botect backend supports and has enabled the server-ingest endpoints. It is disabled by default.

**Tracked pages must not be cached.** Every tracked response carries a page token and a session cookie minted for one visitor, and is sent with `Cache-Control: private, no-store`. A CDN or full-page cache that stores a tracked response anyway serves that visitor's token to everyone who receives the cached copy: their browser events are attributed to the first visitor's session, and once the token expires (15 minutes) they are rejected. The ingest endpoint catches the second case when it can: a batch whose page token was minted for a different visitor than the one sending it is rejected with HTTP 409 instead of being attributed, and one warning per page token is logged with the page id and path, so a cached tracked page shows up in your log rather than as another visitor's session. The check uses the visitor's own `botect_server_session` cookie, which the current collector sends to same-origin endpoints; browsers still holding an older cached collector send none and are accepted on the token alone. Exclude cached pages with `tracking.except`, or track only specific routes with `tracking.scope` (below).

For Laravel, change the existing tracking settings in `config/botect.php`. Turning tracking on turns server ingest on with it; there is no second switch to set:

```php
'tracking' => [
    'enabled' => true,
    'scope' => 'web',
    'inject_collector' => true,
    'except' => ['admin/*'],
],
```

`BOTECT_SERVER_INGEST_ENABLED` is an override, not a requirement. Leave it unset (or empty) and server ingest is on whenever tracking or farm signatures are on. Set it to `false` to switch off server ingest and everything that needs it without editing the configuration: tracking stops, and farm signatures stop being matched and stop fetching their list. `true` keeps the ingest endpoint registered even with both features off. `true`, `(true)`, `1`, `on` and `yes` mean on; any other non-empty value, including `null`, means off.

With `scope` set to `web`, the provider adds tracking to the `web` middleware group and registers `POST /_botect/events`. Eligible successful HTML GET responses receive a signed HttpOnly session cookie and a collector configured to use that local endpoint. Browser forwarding and page observations use the configured delivery mode.

To report non-GET requests without changing their responses, add `tracking.report_only => ['song/*/lyrics']` (default `[]`). Patterns use Laravel's request-path matching and override `tracking.except`; the ingest and challenge paths, enable switches, and middleware scope still apply. Address-list denials skip reporting. Other matching requests use the normal asynchronous page-report delivery for any returned status, including JSON and error responses. Their bodies, cookies, cache headers, and validators remain untouched, and no collector is injected. The report payload does not include the response status. GET behavior is unchanged.

For these reports, a valid `X-Botect-Session` header attaches the observation to that browser session. Tokens must contain 1–128 letters, digits, underscores or hyphens. An absent or invalid header falls back to the existing signed session cookie; without a valid cookie, each request gets a fresh session. Header tokens do not count as retained session cookies. This requires backend support for non-GET reports without beacon expectations.

Tracking injects the collector automatically. If you render `@botect` yourself, set `tracking.inject_collector` to `false`. For automatic injection under a nonce-based CSP, supply a `csp_nonce` request attribute.

Rebuild Laravel's configuration and route caches after changing the server-ingest setting, the tracking settings, or the ingest path.

### Forwarded event timestamps and validation failures

Server event forwarding requires Botect API v0.9.6 or later. Deploy that API before
upgrading this SDK; the collector's switch to `sent_at` is a separate later rollout
after customers upgrade the SDK.

`forwardEvents()` accepts per-event `sent_at` or legacy `received_at` from the
collector and forwards the browser time as `sent_at` only, preserving its
precision. At least one is required. If both are supplied, both must be valid and
name the same instant. Timestamps must use UTC `YYYY-MM-DDTHH:MM:SSZ` with an
optional 1–6 digit fractional part before `Z`, and fall within the inclusive bounds
`1970-01-02T00:00:00Z` through `2038-01-18T00:00:00Z`. There is no recency window;
invalid timestamps reject the batch without dropping or clamping individual events.

Every forwarded event also carries the same `relayed_at`: your server's receipt
time in UTC with six fractional digits. Laravel captures it at ingest-controller
entry. Plain PHP defaults to entry into the forwarding action. A plain-PHP handler
can capture an earlier receipt time and pass it as the optional sixth argument:

```php
$relayedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
// Decode and validate the request using your application's normal handler.
$queued = $botect->forwardEvents(
    $pageToken,
    $body,
    sessionCookie: $sessionCookie,
    relayedAt: $relayedAt,
);
```

Supply this timestamp from your server, never from browser input or headers.
Browser-supplied `relayed_at` is rejected. Relay timestamps obey the same fixed
bounds; retries reuse the captured timestamp. The existing one-hour delivery
lifetime is unchanged.

HTTP 422 delivery failures expose sanitized failing field names through
`DeliveryException::$validationFields` and the exception message. Laravel's final
failure warning includes `validation_fields`. Response values and validation
messages are never included; malformed responses leave the list empty. HTTP 422
remains non-retryable and the log level remains warning.

Restart long-running queue workers when upgrading. Already queued or spooled
v0.1.7 deliveries keep their original payload, ID, and creation time; the API
accepts their legacy `received_at`. Missing historical `relayed_at` is omitted
rather than reconstructed at delivery time. Newly captured timestamps persist
through queue and spool retries.

### Which address is reported

Page hits and forwarded events carry the visitor's IP address as your server observed it (`observed_ip`), so Botect can attribute what it sees to the network a request really came from. Getting that address right matters: behind a CDN, load balancer or container overlay network the raw connection comes from the proxy, and reporting that would make every visitor look like one.

The SDK never sends a private or reserved address. What it sends otherwise is decided by `botect.client_ip` (`BOTECT_CLIENT_IP`):

| Value | Reports | Use when |
| --- | --- | --- |
| `auto` (default) | The request address if it is public; otherwise the first public address in a known edge header (`CF-Connecting-IP`, `True-Client-IP`, `Fastly-Client-IP`, `Fly-Client-IP`, `X-Real-IP`, `X-Forwarded-For`), marked **inferred** | You have not configured anything yet |
| `request` | `$request->ip()`, so your application's trusted-proxy configuration | Your proxies are already configured correctly |
| `cloudflare` | `CF-Connecting-IP` | Your origin sits behind Cloudflare |
| `header:<Name>` | Any single header, for example `header:True-Client-IP` | Another CDN or load balancer sets a header you trust |
| A class name | Your own [`ClientIpResolver`](src/Laravel/Contracts/ClientIpResolver.php) | Your application already knows how to find the client address |

`auto` is a guess, and Botect treats guessed addresses accordingly: the events are still scored, but the address is kept for diagnostics only. It is never used for IP-based signals, never becomes the session's address, and cannot get an address listed for enforcement. Botect's dashboard shows a warning while a project's deliveries arrive with guessed or missing addresses. When `auto` has to guess, the SDK logs one warning naming the header it used and the setting that would make it explicit. A named header is only safe if the proxy in front of you overwrites it on every request; a header a client can set itself lets anyone report any address.

Plain PHP applications pass the address as the `observedIp` argument to `recordPage()` or the fifth argument (`observedIp`) to `forwardEvents()`, either as a string or as a `Botect\ClientIp`. A string counts as explicit.

### Tracking only some routes

Sites that cache most of their pages should track only the routes that are never cached, such as sign-in, search, and account pages. Set `scope` to `manual` and attach the `botect.track` middleware to those routes:

```php
'tracking' => [
    'enabled' => true,
    'scope' => 'manual',
],
```

```php
Route::get('/search', SearchController::class)->middleware('botect.track');
```

No other route is tracked. `tracking.except` still applies to the routes you attach it to, and the ingest endpoint is registered in both scopes. Keep `@botect` in your layout: on tracked routes it renders the collector bound to that visitor's page token, and everywhere else it renders the standard collector that reports directly to Botect, which is safe to cache.

Resolve a session token from the signed cookie in Laravel:

```php
use Botect\Laravel\Facades\Botect;

$sessionToken = Botect::sessionToken(
    (string) request()->cookie(config('botect.cookie_name'), ''),
);
```

An absent or invalid cookie returns `null`; check for a token before calling `loggedIn()` or `verdict()`.

Plain PHP applications can build the same integration using `page()`, `sessionCookie()`, `recordPage()`, `collector($page)`, and `forwardEvents()`. Set `serverIngestEnabled: true` in `Configuration`, and implement the local POST handler at `ingestPath` to pass the signed page token and decoded collector body to `forwardEvents()`. Pass the raw value of the visitor's session cookie as its fourth argument and answer `Botect\Exceptions\SessionMismatchException` (an `InvalidArgumentException`) with HTTP 409; a missing or unverifiable cookie is ignored. The plain PHP core does not register routes or set cookies for you.

### Signed crawler requests

SDK v0.8.0 requires botect-web v0.12.13 or later for `web_bot_auth` on page hits. Deploy that release first. Older servers reject page hits containing the new field.

Laravel captures Web Bot Auth evidence for tracked HTTPS GETs and pages reported during crowd denials. Botect verifies signatures asynchronously. Verification applies to the session and can influence later verdicts. A signature never bypasses a local challenge or block.

A valid signature for another site could be relayed to an origin that accepts arbitrary Host headers. Cloudflare protection depends on routing and origin isolation. Configure trusted proxies to overwrite the forwarded host, scheme and port with the original request values.

By default Laravel forwards evidence only for the exact hostname of `config('app.url')` (normally `APP_URL`). A missing or invalid HTTP(S) URL or the default `http://localhost` disables forwarding, even in production. Ordinary page reports continue.

For multiple domains, set `BOTECT_SIGNED_HOSTS=example.com,www.example.com,example.org` or supply a list in `botect.web_bot_auth.hosts`. This replaces the default. List the apex and www separately. Use ASCII hostnames without schemes or ports and punycode for internationalized names. Matching ignores case and one final dot. An empty list or any invalid entry disables forwarding. Rebuild cached configuration with `php artisan config:cache` after changes. Changes affect new captures only. Queued and spooled reports retain their original evidence.

Every allowed host and port must be under the same trusted control. Ports cannot be restricted. `*.example.com` includes nested subdomains but excludes `example.com`. Never use a wildcard that includes tenant-controlled or delegated subdomains.

The signature must cover `@authority` and `signature-agent`. It can also cover `@method`, `@scheme`, `user-agent`, `accept`, `accept-language` and `accept-encoding`. The page report includes the three signature fields, the effective authority and exact values of the additional headers covered. Signatures requiring paths, queries, cookies, credentials or other fields are skipped. Missing, ambiguous or oversized evidence leaves ordinary tracking intact. Keep queues and spool files private because they can temporarily hold these values. Browser events carry no signing evidence.

In plain PHP, capture the original headers before application code changes them. Use the effective scheme and authority from trusted server configuration or proxy handling. Pass your canonical hosts as `allowedHosts`: without it, or with `null` or an empty list, nothing is forwarded and the page is recorded as usual. Never trust the Host header blindly. Supply header values as strings or lists of strings, preserving duplicates.

```php
$evidence = \Botect\WebBotAuthRequest::capture(
    $method, $scheme, $authority, $headers,
    allowedHosts: ['example.com', 'www.example.com'],
);
$botect->recordPage($page, $method, $path, array_keys($headers), webBotAuth: $evidence);
```

## Optional Laravel enforcement

Enable `enforcement.enabled` in `config/botect.php`, then apply the middleware to the routes you want to protect:

```php
use Illuminate\Support\Facades\Route;

Route::get('/checkout', CheckoutController::class)
    ->middleware('botect.enforce');
```

Use your application's controller. The middleware uses cached `verdict()` reads, so choose a persistent Laravel cache store for evidence to survive between requests. It needs a valid Botect server session cookie or a `botect.session_token` request attribute supplied by your integration; adding it alone does not connect a direct browser session to Laravel.

The default handler returns HTTP 403 for `block` and HTTP 429 with `Retry-After: 5` for `delay`. It allows `allow`, `log`, `challenge`, and unavailable evidence. To implement an actual challenge flow or different responses, provide a class implementing [`Botect\Laravel\Contracts\VerdictHandler`](src/Laravel/Contracts/VerdictHandler.php) and configure `enforcement.handler` to use it.

## Farm signature matching (opt-in)

The SDK can keep Botect's farm signature list locally and act on matches without a
visitor-path request to Botect. This is separate from session scores. Enable it
only after your Botect server supports `/farm-signatures` and the
project's internal SDK switch is enabled. It requires a private key.

Two settings control it, a switch and an action, and both can come from the environment:

| Setting | Environment variable | Values | Default |
| --- | --- | --- | --- |
| `enforcement.farm_signatures.enabled` | `BOTECT_FARM_SIGNATURES_ENABLED` | `true`, `false` | `false` |
| `enforcement.farm_signatures.action` | `BOTECT_FARM_SIGNATURES_ACTION` | `observe`, `challenge`, `block` | `observe` |

The action says what happens to a page load that matches the list:

- `observe`: nothing. The list is fetched and kept current and `Botect::matchFarmSignature()` answers a match with the action `observe`, but the `botect.enforce` middleware stops no one. Use it to count what the list would stop before you act on it.
- `challenge`: the visitor gets the JavaScript challenge page.
- `block`: the visitor is refused with HTTP 403.

For the switch, `true`, `(true)`, `1`, `on` and `yes` turn it on, and any other value, including `no`, `off` and an
empty value, turns it off. The action ignores case and surrounding spaces; any other value, including an empty
one, fails at boot. With a cached configuration, run `php artisan config:cache` again after changing either one.

In Laravel, attach `botect.enforce` to the routes you protect and set `botect.enforcement.enabled`
as well: the farm signature switch alone cannot bypass the parent enforcement switch. Server ingest
turns on with farm signatures (see `BOTECT_SERVER_INGEST_ENABLED` under server tracking). Tracking need
not be enabled: a crowd denial reports the original GET itself and sets the signed session cookie. If the
local dispatcher refuses that report, the request is allowed. `TrackPage` reuses
that Page and does not report it twice or inject the collector into a denial.

With enforcement on, the middleware also reads each visitor's cached verdict (Get verdict)
and refreshes it in the background. A site that enforces verdicts somewhere else, such as
an edge list, can set `botect.enforcement.get_verdict` to `false`: farm signatures are then
matched on their own, with no verdict read and no verdict refresh per visitor.

With the action `observe`, `botect.enforce` can still be used for something else, such as address
lists or Get verdict: neither is affected by the farm signature action.

Upgrading from v0.5.1 or earlier: a `config/botect.php` published before these variables existed sets
`enabled` and `action` directly and ignores the variables, so copy the two `env()` lines from the example
below into it. `enforcement.farm_signatures.enforce` is gone: `'enforce' => false` in a published
configuration is still honoured as `observe`, but replace it with the action. The default action was
`challenge`; a configuration with no `action` line now observes instead of challenging. If you copied the
plain PHP example below, change its `$decision->action !== 'allow'` test to the one shown there, or an
observed match will be refused.

```php
'enforcement' => [
    'enabled' => true,
    'handler' => \Botect\Laravel\DefaultVerdictHandler::class,
    'farm_signatures' => [
        'enabled' => filter_var(env('BOTECT_FARM_SIGNATURES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // observe, challenge or block; invalid values fail at boot
        'action' => strtolower(trim((string) env('BOTECT_FARM_SIGNATURES_ACTION', 'observe'))),
        'path' => '/_botect/challenge',
        'clearance_seconds' => 1800,       // 60–3600 seconds
        'renderer' => \Botect\Support\ChallengePage::class,
        'except' => ['admin/*'],           // default []
    ],
],
```

The SDK evaluates the existing session verdict first; existing block and delay
responses remain in force. Session `challenge` uses the built-in page only with
local opt-in. The configured crowd action never converts that verdict into a block.
Custom `VerdictHandler` implementations retain control; returning null continues
processing. Replace only the HTML by binding `Botect\Contracts\ChallengeRenderer`
or configuring `renderer` with a class implementing `render(array $context): string`.
Context contains `ticket`, `nonce`, `verification_path`, `return_to` and `csp_nonce`.
Changing the renderer does not change proof verification. The default handler renders
its page lazily; a renderer failure or rejected return target does not prevent a
custom verdict handler from running.

Only explicitly signed-out HTML navigation GETs match. An absent Accept header
permits HTML, like `*/*`; an explicit HTML rejection still bypasses enforcement. HEAD, JSON/XHR,
prefetch/prerender (`Sec-Purpose` or legacy `Purpose`), ingest/verifier paths and
configured exclusions bypass crowd enforcement. Unknown login state, a missing,
private or inferred client address, expired snapshots and all unavailable evidence
allow the request. Configure trusted proxies and `botect.client_ip` correctly;
`auto`'s inferred fallback cannot authorize enforcement. Published crawler CIDRs,
bare IPv4/IPv6 host addresses and current trusted-address entries exempt visitors regardless of ordinary crawler
verdict policy. No DNS lookup or farm-range matching is performed.

Persistent protection requires a persistent store. Laravel uses `botect.cache_store`
with atomic locks for mutations; web processes and workers must share it. Snapshot
reads are atomic and do not acquire an exclusive lock. Eligibility is checked before
storage access; the small signature list is checked before loading exemptions. Validated
crawler intervals are packed at publication and reused without CIDR validation or
compilation on ordinary reads. Complete catalogue artifacts are immutable and become
visible through an atomically published snapshot reference. Unsupported locks or
storage outages allow requests. Bind `Botect\Contracts\FarmSignatureStore` for a
custom adapter. Plain PHP accepts `farmSignatureStore` after the existing constructor
or factory arguments; `Botect::create()` selects a private file store when given
`storageDirectory`, otherwise a request-local memory store. Memory-only instances
do not enqueue useless cross-request refreshes; an explicit refresh can populate
that instance until its original expiry. New enforcement storage is scoped by API
URL, site key and a private-key digest. Verdict and spool namespaces remain unchanged.

Refresh is lazy after the snapshot's `refresh_after` (normally five minutes), using
the existing dispatcher and a nonblocking 30-second lease. Dispatch refusal releases
the lease and backs off five seconds. Timeout, connection failure, HTTP 408/425/429
and 5xx preserve the old snapshot until its own expiry and back off 30 seconds.
Authority failures, malformed HTTP 200, unsupported schema and `enabled:false`
invalidate enforcement evidence immediately. Valid `enabled:false` responses retain
their absolute `refresh_after` for the next attempt; HTTP authority failures and
malformed responses use a 30-second failure backoff. Catalogue omission is accepted only with its exact retained
version. A snapshot expires no later than 30 minutes after generation; reading,
fetching or retries never restart its lifetime. The farm-signature list response limit
is 1 MiB; other bundled transport requests retain 262,144 bytes. Custom transports
may implement `ResponseLimitAwareTransport::withResponseLimit(int $bytes): static`.

```bash
php artisan botect:refresh-farm-signatures
php artisan botect:refresh-farm-signatures --dispatch
```

Plain PHP exposes blocking `$botect->refreshFarmSignatures(): bool` and deferred
`$botect->dispatchFarmSignatureRefresh(): bool`. No scheduler is registered. Customers
may optionally schedule `botect:refresh-farm-signatures --dispatch` every minute;
normal lazy refresh is sufficient with deferred delivery. Refresh retries in queue
and spool modes honor both normal retry timing and the store's backoff. Deferred
mode still attempts once. The one-hour delivery lifetime is unchanged.

Both actions return HTTP 403 with `Cache-Control: private, no-store` and remove
validators and Content-Length. Block returns plain text, issues no ticket or
clearance, and cannot be bypassed by an existing clearance. A human sharing a flagged
header set has no way through a block; **challenge is recommended**. Observed-zero
crawler use is not a guarantee: an rDNS-only crawler newly using a listed signature can
be challenged or blocked until evidence changes or enforcement is disabled. A
JavaScript-capable automated client passes the challenge; this is not proof of humanity.

Challenges require JavaScript and cookies. The bundled page falls back to its own
SHA-256 implementation when SubtleCrypto is unavailable, including ordinary HTTP
origins, without changing the proof. Missing browser APIs, network failures and
rejected or expired proofs display an actionable message and a user-triggered reload
button. The reload obtains a fresh challenge; it does not bypass verification.
Valid percent-encoded spaces are retained in return paths and queries.
The page uses a 120-second ticket bound
to the exact address, session, user agent, origin and project. A same-origin JSON
POST proves the nonce exchange and returns 204 with `botect_challenge_pass`. The
clearance is signed separately, HttpOnly, host-only, path `/`, SameSite=Lax and
Secure on HTTPS. It binds IPv4 /24 or IPv6 /64 plus session, user agent, origin and
project; it never bypasses a session block/delay or a crowd block. Laravel excludes
this independently signed clearance cookie from EncryptCookies when farm signature matching
are enabled; its reader also accepts an encrypted cookie. Normal session cookies
continue using the application's cookie-encryption policy.

The bundled page sets a nonce-based CSP allowing its script and same-origin proof
POST, plus `Referrer-Policy: no-referrer`. It honors a `csp_nonce` request attribute.
Additional host CSP headers must permit the same nonce and connection; test them
in a browser. Keep the verifier outside `web`, as the provider registers it; no
application CSRF exemption is needed. Rebuild route/config caches after changes.

Run `botect.enforce` **ahead of application response-cache middleware**. Exclude the
verifier and SDK denial responses from application, CDN and page caches that ignore
HTTP cache directives. An outer cache must never replay a denial to an exempt
visitor. A CDN answering before PHP bypasses enforcement entirely. Retain the
existing exclusions for tracked pages and their per-visitor collector tokens.

Laravel logs best-effort `challenge_issued`, `block_issued` and `clearance_issued`
events through PSR-3. Plain PHP accepts an optional `challengeLogger` closure
`function (string $event, array $context): void` after the existing arguments. Fields
are source, reason, nullable signature and the /24 or /64 network prefix; clearance
logs contain source and prefix only. Crowd issuance is logged after report acceptance;
clearance reuse is not logged. Logging failures are ignored. No raw address, user
agent, session, path, ticket, proof or clearance is logged by these events.

Upgrading from v0.2.0 or v0.3.0 with this feature already on: let pending refresh
jobs finish first (queued, delayed, retrying, or spooled), because a refresh queued
under the old operation name cannot be run by this version. A list stored by those
versions is not read either; requests are allowed until the first refresh.

Upgrade queue/spool consumers and restart long-running workers **before** enabling
new producers: older workers cannot deserialize the new operation. New consumers
process existing deliveries without rewriting IDs, timestamps or payloads. Do not
purge outstanding work. Then enable local protection, verify it, and enable the
project's server switch. Local opt-out is immediate; server opt-out propagates on
refresh, bounded by the existing snapshot's 30-minute expiry.

### Plain PHP mounting example

Mount the following handler before your application routes; it requires HTTPS and
a trusted server-resolved client address. Replace the explicitly signed-out state
with your application's nullable auth result, and set the trusted origin to your
site. The ordinary page collector and event endpoint remain your existing setup.
All token, verifier, renderer and cookie-value classes below are framework independent.

```php
<?php
require __DIR__.'/vendor/autoload.php';

use Botect\Actions\VerifyChallengeAction;
use Botect\Botect;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Support\ChallengePage;
use Botect\Support\ChallengeTokens;

$config = new Configuration(
    siteKey: (string) getenv('BOTECT_SITE_KEY'),
    privateKey: (string) getenv('BOTECT_PRIVATE_KEY'),
    serverIngestEnabled: true,
    farmSignaturesEnabled: true,
    farmSignatureAction: 'challenge',
    challengePath: '/_botect/challenge',
    clearanceSeconds: 1800,
);
$botect = Botect::create($config, storageDirectory: __DIR__.'/var/botect');
$tokens = new ChallengeTokens($config);
$origin = 'https://www.example.com'; // Trusted configuration, never an arbitrary Host header.
$ip = ClientIp::fromString($_SERVER['REMOTE_ADDR'] ?? null, ClientIp::SOURCE_REQUEST);
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH);
$sessionCookie = $_COOKIE['botect_server_session'] ?? null;
$session = $botect->sessionToken($sessionCookie ?? '');
$cookieOptions = ['expires' => 0, 'path' => '/', 'secure' => true,
    'httponly' => true, 'samesite' => 'Lax']; // No Domain: host-only.
$noStore = static function (): void {
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    foreach (['ETag', 'Last-Modified', 'Content-Length'] as $name) { header_remove($name); }
};

if ($path === $config->challengePath) {
    $noStore();
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    $json = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) === 'application/json';
    $sameOrigin = ($_SERVER['HTTP_ORIGIN'] ?? '') === $origin
        && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') !== 'cross-site';
    $proof = $json && strlen($raw) <= 4096 ? json_decode($raw, true, 8) : null;
    $verified = $method === 'POST' && $sameOrigin && is_array($proof) && $session !== null && $ip !== null
        ? (new VerifyChallengeAction($tokens))->execute($proof, $session, $ip, $ua, $origin) : null;
    if ($verified === null) { http_response_code(403); exit; }
    setcookie('botect_challenge_pass', $verified['clearance'],
        array_replace($cookieOptions, ['expires' => time() + $config->clearanceSeconds]));
    $botect->logChallenge('clearance_issued', $verified['source'], $ip);
    http_response_code(204);
    exit;
}

// Preserve the server API's observed name order; never sort.
$headers = function_exists('getallheaders') ? getallheaders() : [];
$names = array_keys($headers);
$accept = $_SERVER['HTTP_ACCEPT'] ?? '*/*';
$allowsHtml = false;
$specificity = -1;
foreach (explode(',', $accept) as $item) {
    $parts = array_map('trim', explode(';', strtolower($item)));
    $quality = 1.0;
    foreach (array_slice($parts, 1) as $parameter) {
        if (str_starts_with($parameter, 'q=')) { $quality = (float) substr($parameter, 2); }
    }
    $rank = match ($parts[0]) { 'text/html' => 2, 'text/*' => 1, '*/*' => 0, default => -1 };
    if ($rank > $specificity) { $specificity = $rank; $allowsHtml = $quality > 0; }
}
$htmlNavigation = $allowsHtml
    && ! str_contains(strtolower($accept), 'application/json')
    && ! str_contains(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'json')
    && strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest';
$excluded = in_array($path, [$config->ingestPath, $config->challengePath], true)
    || str_starts_with((string) $path, '/admin/')
    || preg_match('/\b(prefetch|prerender)\b/i',
        ($_SERVER['HTTP_SEC_PURPOSE'] ?? '').' '.($_SERVER['HTTP_PURPOSE'] ?? '')) === 1;
$loggedIn = false; // Replace with your server's true/false/null auth result.
$decision = $botect->matchFarmSignature($method, $names, $ip, $loggedIn, $ua, $htmlNavigation, $excluded);
$cleared = $decision->action === 'challenge' && $session !== null && $ip !== null
    && $tokens->hasClearance($_COOKIE['botect_challenge_pass'] ?? '', $session, $ip, $ua, $origin);
$challengeContext = null;
if ($decision->action === 'challenge' && ! $cleared) {
    // Invalid return targets or signing uncertainty allow the application request.
    try {
        $page = $botect->page($sessionCookie, $loggedIn);
        $challengeContext = $tokens->issue($page, $ip, $ua, $origin, $uri, 'crowd');
    } catch (\Throwable) { $decision = new \Botect\FarmSignatureDecision; }
}
// Stop the visitor only on challenge and block. With the action `observe` a match is yours to count
// ($decision->signature); the visitor gets the page.
if (in_array($decision->action, ['challenge', 'block'], true) && ! $cleared) {
    $page ??= $botect->page($sessionCookie, $loggedIn);
    if ($botect->recordPage($page, $method, (string) $path, $names,
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', observedIp: $ip, userAgent: $ua)) {
        $noStore();
        setcookie('botect_server_session', $botect->sessionCookie($page),
            array_replace($cookieOptions, ['expires' => time() + 30 * 86400]));
        http_response_code(403);
        if ($decision->action === 'block') {
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Forbidden';
        } else {
            $context = $challengeContext;
            $nonce = bin2hex(random_bytes(18));
            header('Content-Type: text/html; charset=UTF-8');
            header("Content-Security-Policy: default-src 'none'; script-src 'nonce-{$nonce}'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
            echo (new ChallengePage)->render($context + [
                'verification_path' => $config->challengePath, 'csp_nonce' => $nonce,
            ]);
        }
        $botect->logChallenge($decision->action.'_issued', 'crowd', $ip, $decision->reason, $decision->signature);
        exit; // Deferred delivery drains after the response, including this original GET.
    }
}
// Continue your application. A surrounding tracking integration must reuse $page
// and skip a second report when the original GET was already accepted above.
```

## Project address lists (opt-in)

Set `botect.enforcement.enabled` and `botect.enforcement.address_lists.enabled` to
`true` and configure a private key. Install `botect.enforce` on each web or API
route group that needs protection, after session/authentication middleware and
before application response caches. The SDK checks the visitor before Get verdict
and farm signatures, including on the first POST. Tracking, server ingest and
farm signatures can all be off. Internal ingest and proof routes are skipped.

Only an explicitly signed-out visitor with a trustworthy, globally routable
address is eligible. A missing or failing login resolver returns unknown and
skips the check. Configure the client-IP resolver for your proxy. Live trusted
ranges and the entire published crawler catalogue exempt a visitor, including
crawlers disallowed by the project's ordinary crawler policy.

A live block address gets a private plain 403 on every method. To soften it,
set `enforcement.address_lists.block_action` to `challenge` (default `block`).
Challenge addresses and farm ranges use the same challenge. An uncleared HTML
navigation GET receives the challenge page. Other uncleared requests receive a
private plain 403 without a ticket or replay. HEAD has an empty body. The path,
renderer and clearance lifetime come from `enforcement.farm_signatures` even
when farm matching is off. A signed clearance applies across challenge sources
where clearance is honored. Independent hard blocks and session delays still apply.

On first use the SDK allows through the address check until a complete snapshot
is ready. Persistent stores refresh on eligible traffic, normally after five
minutes. Individual deadlines apply on every lookup and the whole snapshot
expires after 30 minutes. Warm a quiet site explicitly with
`php artisan botect:refresh-address-lists`. Add `--dispatch` to submit background
work. Pending pages and index compilation resume at checkpoints. Queue/spool
workers use an eight-second work budget and deferred delivery uses the remainder
of its drain. A custom HTTP transport without timeout control makes at most one
call per invocation and can overrun that allowance. An instance-local memory
store requires explicit refresh. Blocking warm-up returns success only while the
published snapshot is usable. Laravel caches store index artifacts as ASCII and
remove staging data and retired generations in batches.

Address denials produce local `block_issued`, `challenge_issued`, or
`challenge_refused` events with `source=address_list`, the matched reason, and
a /24 or /64 network prefix. Proof produces `clearance_issued` with the source
and prefix. Even a report-only POST produces no page hit, billable visitor,
renewal evidence or dashboard stop count when denied. A membership can expire
while the SDK is enforcing it.

Deploy the backend first. Upgrade and restart queue/spool consumers before
enabling producers of `refresh_address_lists`. Before rolling workers back to
v0.4.0, disable producers and drain queued, delayed, retrying and spooled refreshes.

### Plain PHP address enforcement

Use the origin, signed cookie, request classification and verifier from the
plain PHP mounting example above. Supply a private storage directory shared by
the request and maintenance processes. For example:

```php
$config = new Configuration($siteKey, $privateKey, addressListsEnabled: true);
$botect = Botect::create($config, storageDirectory: __DIR__.'/var/botect',
    challengeLogger: static function (string $event, array $fields): void {
        error_log(json_encode([$event, $fields], JSON_THROW_ON_ERROR));
    });
$tokens = new ChallengeTokens($config);
// In a separate CLI maintenance process:
$ready = $botect->refreshAddressLists();
```

Mount the same-origin JSON POST handler for `VerifyChallengeAction` shown above
at `$config->challengePath`. After checking the proof, accept its verified
`source` only when the corresponding feature is enabled (`address_list` here,
or `crowd` and `verdict` for farm signatures with ingest). Issue the signed
clearance cookie and log its source as in that handler.

On application requests, place this branch before verdicts, farm signatures and
page reporting. Use the actual nullable login state from your application.

```php
if (!in_array($path, [$config->ingestPath, $config->challengePath], true)) {
    $decision = $botect->matchAddressList($ip, $loggedIn);
    $cleared = $decision->action === 'challenge' && $session !== null
        && $tokens->hasClearance($_COOKIE['botect_challenge_pass'] ?? '',
            $session, $ip, $ua, $origin); // $session came from sessionToken($sessionCookie).
    if ($decision->action !== 'allow' && !$cleared) {
        $noStore();
        http_response_code(403);
        $event = $decision->action === 'block' ? 'block_issued' : 'challenge_refused';
        $body = $method === 'HEAD' ? '' : 'Forbidden';
        header('Content-Type: text/plain; charset=UTF-8');
        $prefetch = preg_match('/\b(prefetch|prerender)\b/i',
            ($_SERVER['HTTP_SEC_PURPOSE'] ?? '').' '.($_SERVER['HTTP_PURPOSE'] ?? ''));
        $navigation = strtolower($_SERVER['HTTP_SEC_FETCH_MODE'] ?? 'navigate') === 'navigate'
            && in_array(strtolower($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document'), ['document', 'iframe', 'frame'], true);
        if ($decision->action === 'challenge' && $method === 'GET' && $htmlNavigation && $navigation && !$prefetch) {
            try {
                $page = $botect->page($sessionCookie, false);
                $ticket = $tokens->issue($page, $ip, $ua, $origin, $uri, 'address_list');
                $nonce = bin2hex(random_bytes(18));
                $html = (new ChallengePage)->render($ticket + [
                    'verification_path' => $config->challengePath, 'csp_nonce' => $nonce,
                ]);
                setcookie('botect_server_session', $botect->sessionCookie($page), $cookieOptions);
                header('Content-Type: text/html; charset=UTF-8');
                header("Content-Security-Policy: default-src 'none'; script-src 'nonce-{$nonce}'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
                $body = $html;
                $event = 'challenge_issued';
            } catch (\Throwable) {
                // Send the private plain refusal prepared above.
            }
        }
        $botect->logChallenge($event, 'address_list', $ip, $decision->reason);
        echo $body;
        exit;
    }
}
```

## Configuration reference

| Setting | Plain PHP constructor argument | Laravel configuration | Default |
| --- | --- | --- | --- |
| API base URL | `apiUrl` | `botect.api_url` / `BOTECT_API_URL` | `https://api.botect.ai/v1` |
| Collector URL | `collectorUrl` | `botect.collector_url` / `BOTECT_COLLECTOR_URL` | `https://cdn.botect.ai/v1/sdk.js` |
| Server ingest | `serverIngestEnabled` | `botect.server_ingest_enabled` / `BOTECT_SERVER_INGEST_ENABLED` | Plain PHP: `false`. Laravel: unset, which means on whenever tracking or farm signatures are on |
| Farm signatures | `farmSignaturesEnabled` | `botect.enforcement.farm_signatures.enabled` / `BOTECT_FARM_SIGNATURES_ENABLED` | `false` |
| Farm signature action | `farmSignatureAction` | `botect.enforcement.farm_signatures.action` / `BOTECT_FARM_SIGNATURES_ACTION` | `observe` |
| Local ingest path | `ingestPath` | `botect.ingest_path` / `BOTECT_INGEST_PATH` | `/_botect/events` |
| Visitor address source | argument to `recordPage()` / `forwardEvents()` | `botect.client_ip` / `BOTECT_CLIENT_IP` | `auto` |
| Checks bootstrap path | `checkBootstrapPath` | `botect.check_bootstrap_path` / `BOTECT_CHECK_BOOTSTRAP_PATH` | `/_botect/check-bootstrap` |
| Checks timeout per attempt | `checkTimeoutMs` | `botect.check_timeout_ms` / `BOTECT_CHECK_TIMEOUT_MS` | 1,500 ms |
| Lookup connection timeout | `connectTimeoutMs` | `botect.connect_timeout_ms` / `BOTECT_CONNECT_TIMEOUT_MS` | 200 ms |
| Lookup request timeout | `timeoutMs` | `botect.timeout_ms` / `BOTECT_TIMEOUT_MS` | 1,000 ms |
| Delivery connection timeout | `deliveryConnectTimeoutMs` | `botect.delivery_connect_timeout_ms` / `BOTECT_DELIVERY_CONNECT_TIMEOUT_MS` | 1,000 ms |
| Delivery request timeout | `deliveryTimeoutMs` | `botect.delivery_timeout_ms` / `BOTECT_DELIVERY_TIMEOUT_MS` | 5,000 ms |
| Verdict cache lifetime | `verdictTtl` | `botect.verdict_ttl` | 10 seconds |
| Signed page token lifetime | `pageTokenTtl` | `botect.page_token_ttl` | 900 seconds |
| Maximum forwarded body size | `maxBodyBytes` | `botect.max_body_bytes` | 262,144 bytes |

API and collector URLs must be absolute HTTPS URLs. See [`Configuration`](src/Configuration.php) for validation limits and [`config/botect.php`](config/botect.php) for Laravel delivery, cache, cookie, and tracking settings.

### Timeouts

Checks wait 1,500 ms per attempt and admission waits 350 ms per attempt, independently of each other. Other requests use these budgets.

- **Immediate lookups** (`lookupVerdict()`) run inside a visitor's request, so the lookup timeouts stay short: 200 ms to connect and 1,000 ms in total by default. If Botect does not answer in time, the request continues with an allow verdict.
- **Background deliveries** (page hits, forwarded events, logged-in assertions, and cached-verdict refreshes) run in a queue or spool worker where nothing waits on them, so they use the delivery timeouts: 1,000 ms to connect and 5,000 ms in total by default. A delivery that times out or gets a 5xx response is retried by the worker, with backoff, up to five attempts. Retries are not reported to your error tracker; only a delivery that finally fails is logged, once, with its reason, age and attempt count, so a limit that is too short shows up as slower deliveries rather than error reports.
- **Deferred delivery** holds a PHP-FPM worker after the response has been sent, so it keeps the lookup timeouts. Its 1,000 ms drain budget is separate and is checked between deliveries.

Both pairs are capped at 10,000 ms. Laravel's delivery job allows 15 seconds per attempt, so keep the delivery request timeout below that. A custom transport receives the delivery limits only if it implements [`TimeoutAwareTransport`](src/Contracts/TimeoutAwareTransport.php); one that implements only `HttpTransport` uses the limits it was built with for every request.

Delivery values, defaults, and configuration locations are listed in [Choose a delivery mode](#choose-a-delivery-mode). Supplying a storage directory alone enables file verdict caching; it does not select spool delivery.

For custom infrastructure, the core accepts implementations of [`Dispatcher`](src/Contracts/Dispatcher.php), [`VerdictCache`](src/Contracts/VerdictCache.php), and [`HttpTransport`](src/Contracts/HttpTransport.php) (implement [`TimeoutAwareTransport`](src/Contracts/TimeoutAwareTransport.php) as well to receive the delivery timeouts). Laravel applications can bind those contracts in their own service provider.

## Documentation and examples

- [Botect documentation](https://docs.botect.ai) — product guides and API reference.
- [Quickstart](https://docs.botect.ai/quickstart) — create a project and start collecting signals.
- [Authentication](https://docs.botect.ai/authentication) — site keys, private keys, and account tokens.
- [How scoring works](https://docs.botect.ai/how-scoring-works) — the scoring model.
- [Rules](https://docs.botect.ai/rules) — configure how Botect handles visitors.
- [Cloudflare enforcement](https://docs.botect.ai/cloudflare-enforcement) — enforce decisions at the edge.
- [Plain PHP example](examples/plain-php.php), [worker example](examples/worker.php), and [Laravel example](examples/laravel.php).

## Development

```bash
composer install
composer check
```

`composer check` runs the test suite and a standalone integration check that rejects any Laravel or Symfony class loading in the plain PHP core. The CI matrix covers PHP 8.3–8.5 and Laravel 12–13, excluding Laravel 13 on PHP 8.3.

Run `php tests/fpm.php` for an isolated PHP-FPM smoke test that verifies response completion before delivery. Set `PHP_FPM_BINARY` if the binary is not at the default system path.

Report SDK bugs and feature requests in [GitHub Issues](https://github.com/botect/botect-php/issues). Include your PHP/Laravel versions and a minimal reproduction, with credentials removed.

## Contributing

See [contributing.md](contributing.md) for setup, testing, and the pull request workflow.

## License

This package is available under the [MIT license](license.md).
