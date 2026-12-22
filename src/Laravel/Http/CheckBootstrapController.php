<?php

declare(strict_types=1);

namespace Botect\Laravel\Http;

use Botect\Laravel\AdmissionGuard;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Router;

final class CheckBootstrapController implements HasMiddleware
{
    // Resolve after the kernel installs the web group. Match the form's cookie
    // encryption without starting a Laravel session or tracking the refresh.
    public static function middleware(): array
    {
        $web = app(Router::class)->resolveMiddleware(['web']);

        return array_values(array_filter($web, static fn ($middleware) => is_string($middleware) && is_a($middleware, EncryptCookies::class, true)));
    }

    public function __invoke(Request $request, AdmissionGuard $guard): JsonResponse
    {
        // Same-origin fetch GETs normally omit Origin.
        $origin = $request->header('Origin');
        $site = $request->header('Sec-Fetch-Site');
        if (($site !== null && $site !== 'same-origin')
            || ($origin !== null && $origin !== $request->getSchemeAndHttpHost())) {
            return response()->json([], 403, ['Cache-Control' => 'private, no-store']);
        }

        $response = $guard->bootstrap();
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        return $response;
    }
}
