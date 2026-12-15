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

            return WebBotAuthRequest::capture($request->method(), $request->getScheme(), $request->getHttpHost(), $request->headers->all());
        } catch (Throwable) {
            return null;
        }
    }
}
