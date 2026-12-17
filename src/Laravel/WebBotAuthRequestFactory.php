<?php

declare(strict_types=1);

namespace Botect\Laravel;

use Botect\WebBotAuthRequest;
use Illuminate\Http\Request;
use Throwable;

final class WebBotAuthRequestFactory
{
    public static function capture(Request $request): ?WebBotAuthRequest
    {
        try {
            if (! $request->hasHeader('Signature') || ! $request->hasHeader('Signature-Input') || ! $request->hasHeader('Signature-Agent')
                || $request->getRealMethod() !== 'GET' || ! $request->isSecure() || count($request->headers->all('host')) > 1) {
                return null;
            }

            return WebBotAuthRequest::capture($request->method(), $request->getScheme(), $request->getHttpHost(), $request->headers->all(), self::allowedHosts());
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private static function allowedHosts(): array
    {
        $hosts = config('botect.web_bot_auth.hosts');
        if ($hosts !== null) {
            return is_array($hosts) ? $hosts : [];
        }

        $url = config('app.url');
        if (! is_string($url) || ! preg_match('~^https?://~i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return [];
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? [$host] : [];
    }
}
