<?php

declare(strict_types=1);

namespace Botect\Actions;

use Botect\ApiClient;
use Botect\CheckResult;
use Botect\ClientIp;
use Botect\Support\CheckEvent;
use Botect\Support\CheckRequestId;
use Botect\Support\HeaderSignature;

final readonly class CheckAction
{
    public function __construct(private ApiClient $api) {}

    public function execute(string $event, string $requestId, ?string $sessionToken, ?string $ticketId, string $ip,
        #[\SensitiveParameter] ?string $email, #[\SensitiveParameter] ?string $emailDomain, ?string $customName, array $headerNames, bool $emailVerified): CheckResult
    {
        if (! CheckRequestId::valid($requestId)) {
            return CheckResult::error(null, 'INVALID_PAYLOAD');
        }
        if (! in_array($event, CheckEvent::EVENTS, true)) {
            return CheckResult::error($requestId, 'UNKNOWN_CHECK_EVENT');
        }
        if (! CheckEvent::valid($event, $customName)
            || ($sessionToken !== null && ! preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $sessionToken))
            || ($ticketId !== null && ($sessionToken === null || ! CheckRequestId::valid($ticketId)))
            || ClientIp::fromString($ip, ClientIp::SOURCE_RESOLVER)?->ip !== $ip
            || count($headerNames) > 18 || array_filter($headerNames, 'is_string') !== $headerNames
            || HeaderSignature::normalize($headerNames) !== $headerNames
            || ($email === null && $emailVerified)
            || ($email !== null && ($emailDomain !== null || substr_count($email, '@') !== 1))
            || ($emailDomain !== null && ($emailDomain === '' || str_contains($emailDomain, '@')))) {
            return CheckResult::error($requestId, 'INVALID_PAYLOAD');
        }

        $fields = ['request_id' => $requestId, 'event' => $event, 'session_token' => $sessionToken, 'ticket_id' => $ticketId, 'ip' => $ip];
        if ($customName !== null) {
            $fields['custom_name'] = $customName;
        }
        if ($headerNames !== []) {
            $fields['header_names'] = $headerNames;
        }
        if ($email !== null) {
            $fields['email'] = $email;
        } elseif ($emailDomain !== null) {
            $fields['email_domain'] = $emailDomain;
        }
        if ($emailVerified) {
            $fields['email_verified'] = true;
        }

        return CheckResult::parse($this->api->evaluateCheck($fields), $requestId, $event, $customName);
    }
}
