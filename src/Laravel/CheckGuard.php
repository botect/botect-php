<?php

declare(strict_types=1);

namespace Botect\Laravel;

use Botect\Botect;
use Botect\CheckResult;
use Botect\Laravel\Contracts\ClientIpResolver;
use Botect\Laravel\Http\VisitorSessionCookie;
use Botect\Support\AdmissionTicket;
use Botect\Support\CheckRequestId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Throwable;

final readonly class CheckGuard
{
    public function __construct(private Request $request, private Botect $botect, private ClientIpResolver $resolver, private VisitorSessionCookie $cookies) {}

    public function __debugInfo(): array
    {
        return [];
    }

    /** Render once in a private, uncached web response. */
    public function collector(?string $cspNonce = null): string
    {
        $page = $this->request->attributes->get('botect.page');
        $cookie = $page === null ? $this->cookies->read($this->request) : $this->botect->sessionCookie($page);
        $bootstrap = AdmissionTicket::bootstrap($this->botect->configuration, $cookie, $this->resolver->resolve($this->request));
        if ($bootstrap === null) {
            return $this->botect->collector($page, $cspNonce);
        }
        Cookie::queue(config('botect.cookie_name'), $bootstrap['cookie'], config('botect.cookie_minutes'), '/', null, true, true, false, 'lax');

        return $this->botect->checkCollector($bootstrap, $page, $cspNonce);
    }

    public function check(string $event, string $requestId, #[\SensitiveParameter] ?string $email = null,
        #[\SensitiveParameter] ?string $emailDomain = null, ?string $customName = null, bool $emailVerified = false): CheckResult
    {
        try {
            $client = $this->resolver->resolve($this->request);
            if ($client === null || $client->inferred) {
                return $this->failed($event, CheckResult::error(CheckRequestId::valid($requestId) ? $requestId : null, 'INVALID_CLIENT_IP'));
            }
            $fields = $this->request->isJson() ? $this->request->json()->all() : $this->request->request->all();
            $session = $fields['botect_session'] ?? null;
            $signed = $fields['botect_ticket'] ?? null;
            $ticket = is_string($session) && is_string($signed)
                ? AdmissionTicket::verify($this->botect->configuration, $session, $signed, $this->cookies->read($this->request), $client)
                : null;

            return $this->botect->check($event, $requestId, $ticket ? $session : null, $ticket?->id, $client->ip,
                $email, $emailDomain, $customName, emailVerified: $emailVerified);
        } catch (Throwable) {
            return $this->failed($event, CheckResult::error(CheckRequestId::valid($requestId) ? $requestId : null, unknown: true));
        }
    }

    /** For failures before Botect::check(), which logs its own. */
    private function failed(string $event, CheckResult $result): CheckResult
    {
        try {
            // Resolved only now: a broken logger or cache must not stop the form from loading.
            app(CheckFailureLogger::class)->log($event, $result);
        } catch (Throwable) {
            // Reporting a failure must never change the answer.
        }

        return $result;
    }
}
