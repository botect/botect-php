<?php

declare(strict_types=1);

namespace Botect\Laravel\Http;

use Botect\Configuration;
use Botect\Contracts\HttpTransport;
use Illuminate\Http\Response;
use Throwable;

final readonly class CollectorController
{
    public function __invoke(): Response
    {
        $checks = request()->query('checks') === '1.9.0';
        $copy = null;
        $ttl = max(1, (int) config('botect.collector_ttl', 3600));
        try {
            $url = app(Configuration::class)->collectorUrl;
            $cache = app('cache')->store(config('botect.cache_store'));
            $key = ($checks ? 'botect:collector:checks:1.9.0:' : 'botect:collector:at1:').hash('sha256', $url);
            $copy = $this->read($cache->get($key), $checks);
            if ($copy === null || now()->timestamp >= $copy['fetched'] + $ttl) {
                $cache->lock($key.':refresh', 15)->get(function () use ($cache, $key, $ttl, $url, $checks, &$copy): void {
                    // Another worker may have refreshed between the first read and the lock.
                    $copy = $this->read($cache->get($key), $checks) ?? $copy;
                    if ($copy !== null && now()->timestamp < $copy['fetched'] + $ttl) {
                        return;
                    }

                    $response = app(HttpTransport::class)->send('GET', $url, ['Accept' => 'application/javascript'], null);
                    if ($response->status !== 200 || ! $this->valid($response->body, $checks)) {
                        return;
                    }

                    // Only freshness expires. Keep the last good script through an outage.
                    $copy = ['body' => $response->body, 'fetched' => now()->timestamp];
                    $cache->forever($key, $copy);
                });
            }
        } catch (Throwable) {
            // A failed refresh, cache write or lock release must not discard a usable copy.
        }

        if ($copy === null) {
            return response('', 503, ['Cache-Control' => 'no-store']);
        }
        $remaining = $copy['fetched'] + $ttl - now()->timestamp;
        $maxAge = min($ttl, $remaining > 0 ? $remaining : 30);

        return response($copy['body'], 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age='.$maxAge,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{body:string, fetched:int}|null */
    private function read(mixed $copy, bool $checks): ?array
    {
        return is_array($copy) && is_int($copy['fetched'] ?? null) && is_string($copy['body'] ?? null)
            && $this->valid($copy['body'], $checks) ? $copy : null;
    }

    private function valid(string $body, bool $checks): bool
    {
        return strlen($body) <= 262144 && str_contains($body, 'data-probe-endpoint')
            && (! $checks || (str_contains($body, 'data-check-bootstrap') && str_contains($body, 'prepareCheck')
                && str_contains($body, 'check_form') && str_contains($body, 'check_snapshot')))
            // Match the probe payload keys even when the collector is minified.
            && preg_match('~\bsession_token\s*:\s*[\w$]+\s*,\s*ticket\s*:[^,{}]+,\s*probe\s*:~', $body) === 1
            && ! str_starts_with(ltrim($body, "\xEF\xBB\xBF \t\n\r\0\x0B\x0C"), '<');
    }
}
