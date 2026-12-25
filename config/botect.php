<?php

declare(strict_types=1);
use Botect\Collector;
use Botect\Laravel\DefaultLoggedInResolver;
use Botect\Laravel\DefaultVerdictHandler;
use Botect\Support\ChallengePage;

// Server ingest switches itself on when tracking or farm signatures need it, so BOTECT_SERVER_INGEST_ENABLED is only
// an override. Unset or empty (Laravel's `empty` and `(empty)` included) leaves it automatic (null); true, (true), 1,
// on and yes force it on; any other value, `null` and `(null)` included, forces it off, which also switches off
// everything that needs it.
$serverIngest = env('BOTECT_SERVER_INGEST_ENABLED', '');
$serverIngest = $serverIngest === '' ? null : filter_var($serverIngest, FILTER_VALIDATE_BOOLEAN);

// Only an absent variable selects app.url. Laravel also parses explicit null and boolean values.
$signedHosts = env('BOTECT_SIGNED_HOSTS', new stdClass);

return [
    'web_bot_auth' => [
        // Comma-separated hostnames, e.g. example.com,www.example.com. An empty list disables forwarding.
        'hosts' => $signedHosts instanceof stdClass ? null : (is_string($signedHosts) ? explode(',', $signedHosts) : []),
    ],
    'site_key' => env('BOTECT_SITE_KEY', ''),
    'private_key' => env('BOTECT_PRIVATE_KEY'),
    'api_url' => env('BOTECT_API_URL', 'https://api.botect.ai/v1'),
    'collector_url' => env('BOTECT_COLLECTOR_URL', 'https://cdn.botect.ai/v1/sdk.js'),

    // null: on whenever `tracking.enabled` or `enforcement.farm_signatures.enabled` is on. See above.
    'server_ingest_enabled' => $serverIngest,
    'ingest_path' => env('BOTECT_INGEST_PATH', '/_botect/events'),
    // How long a form waits for a check, per attempt. There can be two attempts.
    'check_timeout_ms' => (int) env('BOTECT_CHECK_TIMEOUT_MS', 1500),
    'check_bootstrap_path' => env('BOTECT_CHECK_BOOTSTRAP_PATH', '/_botect/check-bootstrap'),
    'probe_path' => env('BOTECT_PROBE_PATH', '/_botect/probe'),
    'collector_path' => env('BOTECT_COLLECTOR_PATH', Collector::ASSET),
    'collector_ttl' => (int) env('BOTECT_COLLECTOR_TTL', 3600),
    'admission_timeout_ms' => (int) env('BOTECT_ADMISSION_TIMEOUT_MS', 350),
    'protected_routes' => [
        'action' => env('BOTECT_PROTECT_ACTION', 'observe'),
        'on_unavailable' => env('BOTECT_PROTECT_ON_UNAVAILABLE', 'allow'),
        'hourly_allow_cap' => (int) env('BOTECT_PROTECT_HOURLY_ALLOW_CAP', 0),
    ],
    // Which address to report as the visitor's with page hits and forwarded
    // events. `auto` uses the request address when it is public and otherwise
    // guesses from the headers common edges set, marking the result inferred
    // (weaker evidence) and logging once. Pin it once you know your setup:
    // `request` (trust your proxy configuration), `cloudflare`
    // (CF-Connecting-IP), `header:<Name>` (any header your edge overwrites),
    // or a class implementing Botect\Laravel\Contracts\ClientIpResolver.
    'client_ip' => env('BOTECT_CLIENT_IP', 'auto'),
    // Reports auth()->check() with tracked pages and verdicts. Set resolver to
    // null to omit the state, or name a class implementing
    // Botect\Laravel\Contracts\LoggedInResolver.
    'logged_in' => [
        'resolver' => DefaultLoggedInResolver::class,
    ],
    'cookie_name' => 'botect_server_session',
    'cookie_minutes' => 60 * 24 * 30,
    'page_token_ttl' => 900,
    'verdict_ttl' => 10,
    // Immediate lookups block a visitor request: keep these short.
    'connect_timeout_ms' => (int) env('BOTECT_CONNECT_TIMEOUT_MS', 200),
    'timeout_ms' => (int) env('BOTECT_TIMEOUT_MS', 1000),
    // Queue and spool deliveries run in a worker where nothing waits on them.
    // Deferred delivery holds a PHP-FPM worker after the response and keeps
    // the short limits above.
    'delivery_connect_timeout_ms' => (int) env('BOTECT_DELIVERY_CONNECT_TIMEOUT_MS', 1000),
    'delivery_timeout_ms' => (int) env('BOTECT_DELIVERY_TIMEOUT_MS', 5000),
    'max_body_bytes' => 262144,

    // deferred needs no worker; spool and queue are explicit durable options.
    'delivery' => env('BOTECT_DELIVERY', 'deferred'),
    'storage_path' => storage_path('app/private/botect'),
    'spool_capacity' => 1000,
    // Optional overrides; null inherits Laravel's connection and its default queue.
    'queue_connection' => env('BOTECT_QUEUE_CONNECTION'),
    'queue' => env('BOTECT_QUEUE'),
    'cache_store' => env('BOTECT_CACHE_STORE'),

    // Tracked responses carry a per-visitor page token and session cookie.
    // Never serve them from a CDN or full-page cache: a cached copy hands one
    // visitor's session to everyone who receives it. See the README.
    'tracking' => [
        'enabled' => false,
        // 'web' tracks every route in the web middleware group; 'manual' tracks
        // only routes that carry the botect.track middleware.
        'scope' => 'web',
        'inject_collector' => true,
        'except' => [],
        // Report matching non-GET requests without changing their responses; overrides except.
        'report_only' => [],
    ],
    // Enforcement is opt-in through the botect.enforce middleware alias.
    'enforcement' => [
        'enabled' => false,
        'handler' => DefaultVerdictHandler::class,
        // Get verdict: read each visitor's cached Botect verdict and refresh it in the background.
        // Set to false to match farm signatures only, with no verdict call per visitor.
        'get_verdict' => true,
        'address_lists' => [
            'enabled' => false,
            'block_action' => 'block',
        ],
        // Farm signatures: header patterns Botect has flagged as bot farms for this project, kept
        // locally and matched on a visitor's first request without calling Botect.
        'farm_signatures' => [
            // true, (true), 1, on and yes switch it on; any other value switches it off.
            'enabled' => filter_var(env('BOTECT_FARM_SIGNATURES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            // What happens to a matching page load, ignoring case and surrounding spaces:
            //   observe    nothing; the list stays loaded for your own counting with Botect::matchFarmSignature()
            //   challenge  the visitor gets the JavaScript challenge page
            //   block      the visitor is refused
            // Any other value fails at boot.
            'action' => strtolower(trim((string) env('BOTECT_FARM_SIGNATURES_ACTION', 'observe'))),
            'path' => '/_botect/challenge',
            'clearance_seconds' => 1800,
            'renderer' => ChallengePage::class,
            'except' => [],
        ],
    ],
];
