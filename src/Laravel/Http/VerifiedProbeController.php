<?php

declare(strict_types=1);

namespace Botect\Laravel\Http;

use Botect\ApiClient;
use Botect\Configuration;
use Botect\Exceptions\DeliveryException;
use Botect\Laravel\Contracts\ClientIpResolver;
use Botect\Support\AdmissionTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use Throwable;

final readonly class VerifiedProbeController
{
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $origin = $request->header('Origin');
            if (($origin !== null && $origin !== $request->getSchemeAndHttpHost()) || $request->header('Sec-Fetch-Site') === 'cross-site') {
                return $this->reply(403);
            }
            if (! $request->isJson()) {
                return $this->reply(415);
            }
            $config = app(Configuration::class);
            if (strlen($request->getContent()) > $config->maxBodyBytes) {
                return $this->reply(413);
            }

            // Decode the original bytes so middleware cannot trim an invalid ticket into a valid one.
            $data = json_decode($request->getContent(), false, 8);
            if (! is_string($data->session_token ?? null) || ! is_string($data->ticket ?? null)
                || ! $this->validProbe($data->probe ?? null)) {
                return $this->reply(422);
            }
            $ticket = AdmissionTicket::verify($config, $data->session_token, $data->ticket,
                app(VisitorSessionCookie::class)->read($request), app(ClientIpResolver::class)->resolve($request));
            if ($ticket === null) {
                return $this->reply(409);
            }

            $accepted = app(ApiClient::class)->verifiedProbe($data->session_token, [
                'ticket_id' => $ticket->id, 'expires_at' => $ticket->expiresAt, 'ip' => $ticket->ip, 'probe' => $data->probe,
            ]);

            return $this->reply($accepted ? 200 : 503);
        } catch (DeliveryException $e) {
            return $this->reply(in_array($e->status, [409, 422], true) ? $e->status : 503);
        } catch (Throwable) {
            return $this->reply(503);
        }
    }

    private function validProbe(mixed $probe): bool
    {
        if (! $probe instanceof stdClass || count((array) $probe) !== 9
            || ! is_string($probe->collector_version ?? null) || ! preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,3}){2}$/D', $probe->collector_version)
            || ! is_array($probe->languages ?? null) || count($probe->languages) > 8) {
            return false;
        }
        foreach (['js_passed', 'webdriver', 'headless_ua', 'headless', 'zero_viewport', 'missing_plugins', 'navigator_anomaly'] as $flag) {
            if (! is_bool($probe->$flag ?? null)) {
                return false;
            }
        }
        foreach ($probe->languages as $language) {
            if (! is_string($language) || $language === '' || mb_strlen($language, 'UTF-8') > 64) {
                return false;
            }
        }

        return true;
    }

    private function reply(int $status): JsonResponse
    {
        return response()->json(['accepted' => $status === 200], $status, ['Cache-Control' => 'private, no-store']);
    }
}
