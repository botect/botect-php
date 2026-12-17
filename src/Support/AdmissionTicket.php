<?php

declare(strict_types=1);

namespace Botect\Support;

use Botect\ClientIp;
use Botect\Configuration;

final readonly class AdmissionTicket
{
    private function __construct(public string $id, public int $expiresAt, public string $ip) {}

    /** @return array{session_token:string, ticket:string, cookie:string}|null */
    public static function bootstrap(Configuration $config, ?string $cookie, ?ClientIp $client): ?array
    {
        $ip = self::trusted($client);
        if ($ip === null || $config->privateKey === null) {
            return null;
        }

        // PageTokens already chooses a signed session or generates one, with a fresh 128-bit id.
        $tokens = new PageTokens($config);
        $page = $tokens->mint($cookie);
        $mac = self::mac($config, $page->id, $page->issuedAt, $page->sessionToken, $ip);

        return [
            'session_token' => $page->sessionToken,
            'ticket' => "at1.{$page->id}.{$page->issuedAt}.{$mac}",
            'cookie' => $tokens->cookie($page),
        ];
    }

    public static function verify(Configuration $config, string $token, string $ticket, ?string $cookie, ?ClientIp $client, ?int $now = null): ?self
    {
        $ip = self::trusted($client);
        if ($ip === null || $cookie === null || (new PageTokens($config))->readCookie($cookie) !== $token
            || ! preg_match('/^at1\.([a-f0-9]{32})\.([1-9][0-9]{0,17})\.([A-Za-z0-9_-]{43})$/D', $ticket, $parts)) {
            return null;
        }
        [, $id, $issued, $mac] = $parts;
        $now ??= time();
        $iat = (int) $issued;
        if ($iat > $now || $now >= $iat + 60 || ! hash_equals(self::mac($config, $id, $iat, $token, $ip), $mac)) {
            return null;
        }

        return new self($id, $iat + 60, $ip);
    }

    private static function trusted(?ClientIp $client): ?string
    {
        return $client === null || $client->inferred ? null : ClientIp::fromString($client->ip, $client->source)?->ip;
    }

    private static function mac(Configuration $config, string $id, int $iat, string $token, string $ip): string
    {
        $message = implode("\n", ['botect:protected-route:at1', $config->siteKey, $id, $iat, $token, bin2hex(inet_pton($ip))]);

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $message, $config->privateKey, true)), '+/', '-_'), '=');
    }
}
