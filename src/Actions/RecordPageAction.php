<?php

declare(strict_types=1);

namespace Botect\Actions;

use Botect\ClientIp;
use Botect\Configuration;
use Botect\Contracts\Dispatcher;
use Botect\Delivery;
use Botect\Operation;
use Botect\Page;
use Botect\Support\HeaderSignature;
use Botect\WebBotAuthRequest;
use Throwable;

final readonly class RecordPageAction
{
    public function __construct(private Configuration $configuration, private Dispatcher $dispatcher) {}

    /** Header names are best-effort PHP observation order, never original wire order.
     * The user agent is sent as the visitor's browser sent it; Botect hashes it on
     * arrival and stores only the hash and the device, OS and browser it names.
     *
     * @param  list<string>  $headerNames
     */
    public function execute(Page $page, string $method, string $path, array $headerNames = [], string $acceptLanguage = '', int $durationMs = 0, ClientIp|string|null $observedIp = null, string $userAgent = '', ?WebBotAuthRequest $webBotAuth = null): bool
    {
        if (! $this->configuration->serverIngestEnabled) {
            return false;
        }
        try {
            $method = strtoupper($method);
            if (! in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'], true)) {
                $method = 'OTHER';
            }
            $headers = HeaderSignature::normalize($headerNames);
            $languages = [];
            foreach (explode(',', substr($acceptLanguage, 0, 256)) as $item) {
                $language = strtolower(trim(explode(';', $item, 2)[0]));
                if (preg_match('/^[a-z]{2,3}(?:-[a-z]{2}|-[0-9]{3})?$/D', $language)) {
                    $languages[] = $language;
                }
            }
            $path = explode('#', explode('?', $path, 2)[0], 2)[0];
            $payload = [
                'schema_version' => 1,
                'page_id' => $page->id,
                'session_token' => $page->sessionToken,
                'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', $page->issuedAt),
                'method' => $method,
                'path_hash' => hash_hmac('sha256', $path, (string) $this->configuration->privateKey),
                'header_names' => $headers,
                'languages' => array_slice(array_values(array_unique($languages)), 0, 10),
                'had_session_cookie' => $page->hadSessionCookie,
                'duration_ms' => max(0, min(86400000, $durationMs)),
                'ja4' => null,
            ];
            if ($page->loggedIn !== null) {
                $payload['logged_in'] = $page->loggedIn;
            }
            $userAgent = self::userAgent($userAgent);
            if ($userAgent !== null) {
                $payload['user_agent'] = $userAgent;
            }

            if ($method === 'GET' && $webBotAuth !== null) {
                $payload['web_bot_auth'] = $webBotAuth->toPayload();
            }

            // A plain string is the application's own answer: explicit, not inferred.
            $observed = $observedIp instanceof ClientIp ? $observedIp : ClientIp::fromString($observedIp, ClientIp::SOURCE_RESOLVER);
            if ($observed !== null) {
                $payload += $observed->toPayload();
            }

            return $this->dispatcher->dispatch(Delivery::make(Operation::RecordPage, $page->sessionToken, $payload, $page->id));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Up to 1,024 bytes of a valid UTF-8 user agent, cut on a character
     * boundary; null when there is none. A header that is not valid UTF-8 is
     * left out rather than sent, because it would fail JSON encoding and lose
     * the whole page record. Needs no mbstring, which the SDK does not require.
     */
    private static function userAgent(string $userAgent): ?string
    {
        if ($userAgent === '' || preg_match('//u', $userAgent) !== 1) {
            return null;
        }
        $cut = substr($userAgent, 0, 1024);
        while ($cut !== '' && preg_match('//u', $cut) !== 1) {
            $cut = substr($cut, 0, -1);
        }

        return $cut === '' ? null : $cut;
    }
}
