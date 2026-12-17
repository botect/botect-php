<?php

declare(strict_types=1);

namespace Botect\Laravel;

use Botect\Admission;
use Botect\Botect;
use Botect\Configuration;
use Botect\Laravel\Contracts\ClientIpResolver;
use Botect\Laravel\Http\VisitorSessionCookie;
use Botect\Support\AdmissionTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

final readonly class AdmissionGuard
{
    public function __construct(private Request $request) {}

    public function bootstrap(): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $data = AdmissionTicket::bootstrap(app(Configuration::class), app(VisitorSessionCookie::class)->read($this->request),
                app(ClientIpResolver::class)->resolve($this->request));
            if ($data !== null) {
                $cookie = new Cookie(config('botect.cookie_name'), $data['cookie'], time() + 60 * config('botect.cookie_minutes'), '/', null, true, true, false, 'lax');
                unset($data['cookie']);

                return response()->json($data, 200, $headers)->withCookie($cookie);
            }
        } catch (Throwable) {
        }

        return response()->json([], 503, $headers);
    }

    public function check(string $route): GuardResult
    {
        $observe = config('botect.protected_routes.action', 'observe') === 'observe';
        try {
            $result = app(Botect::class)->admit((string) $this->request->header('X-Botect-Session'), $route);
        } catch (Throwable) {
            $result = Admission::retry();
        }
        $fallback = ! $observe && $result->decision === 'unavailable' && $this->allowUnavailable();
        $allowed = $observe || $result->decision === 'admit' || $fallback;
        try {
            app(LoggerInterface::class)->info('botect.admission', [
                'route' => $route, 'request_id' => $result->requestId, 'decision' => $result->decision,
                'reason' => $result->reason, 'observe' => $observe, 'allowed' => $allowed, 'unavailable_allow' => $fallback,
            ]);
        } catch (Throwable) {
        }

        return new GuardResult($allowed, $result);
    }

    private function allowUnavailable(): bool
    {
        try {
            $cap = (int) config('botect.protected_routes.hourly_allow_cap', 0);
            if ($cap < 1 || config('botect.protected_routes.on_unavailable', 'allow') !== 'allow') {
                return false;
            }
            $cache = app('cache')->store(config('botect.cache_store'));
            $key = 'botect:unavailable:'.app(Configuration::class)->namespace().':'.intdiv(now()->getTimestamp(), 3600);

            // Keep the count bounded. A contended lock or failed write grants no allowance.
            return $cache->lock($key.':lock', 5)->get(static function () use ($cache, $key, $cap): bool {
                // Redis can return integer counters as decimal strings.
                $used = filter_var($cache->get($key, 0), FILTER_VALIDATE_INT);

                return is_int($used) && $used >= 0 && $used < $cap && $cache->put($key, $used + 1, 3600);
            }) === true;
        } catch (Throwable) {
            return false;
        }
    }
}
