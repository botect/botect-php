<?php

declare(strict_types=1);
use Botect\Botect;
use Botect\Collector;
use Botect\Configuration;
use Botect\Exceptions\SessionMismatchException;
use Botect\Http\Response;
use Botect\Support\HeaderSignature;
use Botect\Support\PageTokens;
use Botect\Testing\ArrayVerdictCache;
use Botect\Testing\FakeDispatcher;
use Botect\Tests\FakeTransport;
use Botect\WebBotAuthRequest;
use Illuminate\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->config = new Configuration('pk_test', 'sk_secret', serverIngestEnabled: true, ingestPath: '/collect/a1b2c3');
    $this->tokens = new PageTokens($this->config);
    $this->dispatcher = new FakeDispatcher;
    $this->sdk = new Botect($this->config, $this->dispatcher, new ArrayVerdictCache, new FakeTransport);
});

/** @return array<string, mixed> */
function decodePageToken(string $token): array
{
    [$body] = explode('.', $token, 2);

    return json_decode(base64_decode(strtr($body, '-_', '+/'), true), true, 8, JSON_THROW_ON_ERROR);
}

/** @param array<string, mixed> $data */
function signPageToken(array $data): string
{
    $body = rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $signature = hash_hmac('sha256', 'botect:page:pk_test:'.$body, 'sk_secret');

    return $body.'.'.$signature;
}

test('page tokens expire, resist tampering, and are scoped to site and signing key', function (): void {
    $page = $this->tokens->mint(now: 1000);
    expect($this->tokens->verify($page->token, 1001)?->sessionToken)->toBe($page->sessionToken)
        ->and($this->tokens->verify($page->token, 1900))->toBeNull()
        ->and($this->tokens->verify($page->token.'a', 1001))->toBeNull()
        ->and($this->tokens->verify($page->token, 900))->toBeNull()
        ->and((new PageTokens(new Configuration('pk_other', 'sk_secret')))->verify($page->token, 1001))->toBeNull()
        ->and((new PageTokens(new Configuration('pk_test', 'rotated_secret')))->verify($page->token, 1001))->toBeNull();
});

test('page tokens preserve a nullable login state without changing legacy bodies', function (?bool $loggedIn): void {
    $page = $this->tokens->mint(now: 1000, loggedIn: $loggedIn);
    $body = decodePageToken($page->token);
    $verified = $this->tokens->verify($page->token, 1001);

    expect($page->loggedIn)->toBe($loggedIn)
        ->and($verified?->loggedIn)->toBe($loggedIn);
    if ($loggedIn === null) {
        [$encodedBody] = explode('.', $page->token, 2);
        $legacyBody = rtrim(strtr(base64_encode(json_encode([
            'v' => 1,
            'id' => $page->id,
            'session' => $page->sessionToken,
            'iat' => 1000,
            'exp' => 1900,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        expect($body)->not->toHaveKey('li')
            ->and(array_keys($body))->toBe(['v', 'id', 'session', 'iat', 'exp'])
            ->and($encodedBody)->toBe($legacyBody);
    } else {
        expect($body['li'])->toBe($loggedIn);
    }
})->with(['logged in' => true, 'logged out' => false, 'not said' => null]);

test('page tokens reject non-boolean and tampered login state', function (mixed $loggedIn): void {
    $page = $this->tokens->mint(now: 1000, loggedIn: true);
    $body = decodePageToken($page->token);
    $body['li'] = $loggedIn;

    expect($this->tokens->verify(signPageToken($body), 1001))->toBeNull();
})->with(['integer' => 1, 'string' => 'true']);

test('changing a signed page login state invalidates the token', function (): void {
    $page = $this->tokens->mint(now: 1000, loggedIn: true);
    [$body, $signature] = explode('.', $page->token, 2);
    $data = decodePageToken($page->token);
    $data['li'] = false;
    $tamperedBody = rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

    expect($tamperedBody)->not->toBe($body)
        ->and($this->tokens->verify($tamperedBody.'.'.$signature, 1001))->toBeNull();
});

test('signed session cookies persist sessions but every page gets a fresh identity', function (): void {
    $page = $this->sdk->page();
    $cookie = $this->sdk->sessionCookie($page);
    $next = $this->sdk->page($cookie);
    expect($next->sessionToken)->toBe($page->sessionToken)->and($next->id)->not->toBe($page->id)
        ->and($page->hadSessionCookie)->toBeFalse()->and($next->hadSessionCookie)->toBeTrue()
        ->and($this->sdk->sessionToken($cookie.'x'))->toBeNull()
        ->and($this->sdk->page($page->sessionToken)->sessionToken)->not->toBe($page->sessionToken);
});

test('records only bounded structural request metadata', function (): void {
    $page = $this->sdk->page();
    expect($this->sdk->recordPage($page, 'GET', '/people/alice@example.com?secret=password', ['Host', 'Authorization', 'User-Agent', 'Cookie', 'X-alice@example.com', 'Accept-Language'], 'en-US,en;q=0.9,alice@example.com', 27))->toBeTrue();
    $payload = $this->dispatcher->deliveries[0]->payload;
    expect($payload['header_names'])->toBe(['host', 'user-agent', 'cookie', 'accept-language'])
        ->and($payload['languages'])->toBe(['en-us', 'en'])
        ->and($payload['ja4'])->toBeNull()->and($payload['duration_ms'])->toBe(27)
        ->and(json_encode($payload))->not->toContain('alice', 'password', 'Authorization', $page->token);
    $this->sdk->recordPage($page, 'GET', '/people/alice@example.com?other=value');
    expect($this->dispatcher->deliveries[1]->payload['path_hash'])->toBe($payload['path_hash']);
});

test('a page record carries the user agent only when one is given, cut to 1,024 bytes', function (): void {
    $page = $this->sdk->page();
    $this->sdk->recordPage($page, 'GET', '/');
    $this->sdk->recordPage($page, 'GET', '/', userAgent: 'Mozilla/5.0 (X11; Linux x86_64)');
    $this->sdk->recordPage($page, 'GET', '/', userAgent: str_repeat('é', 600));
    [$none, $given, $long] = array_map(fn ($delivery) => $delivery->payload, $this->dispatcher->deliveries);
    expect($none)->not->toHaveKey('user_agent')
        ->and($given['user_agent'])->toBe('Mozilla/5.0 (X11; Linux x86_64)')
        ->and(strlen($long['user_agent']))->toBe(1024)->and(preg_match('//u', $long['user_agent']))->toBe(1);
});

test('a user agent that is not valid UTF-8 is left out and the page record still goes', function (): void {
    expect($this->sdk->recordPage($this->sdk->page(), 'GET', '/', userAgent: "Mozilla/5.0 \xC3\x28"))->toBeTrue()
        ->and($this->dispatcher->deliveries[0]->payload)->not->toHaveKey('user_agent');
});

test('server payloads include only an explicitly known login state', function (?bool $loggedIn): void {
    $page = $this->sdk->page(loggedIn: $loggedIn);
    $body = ['events' => [['request_id' => 'event_1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['js_passed' => true]]]];

    expect($this->sdk->recordPage($page, 'GET', '/'))->toBeTrue()
        ->and($this->sdk->forwardEvents($page->token, $body))->toBeTrue();
    foreach ($this->dispatcher->deliveries as $delivery) {
        if ($loggedIn === null) {
            expect($delivery->payload)->not->toHaveKey('logged_in');
        } else {
            expect($delivery->payload['logged_in'])->toBe($loggedIn);
        }
    }
})->with(['logged in' => true, 'logged out' => false, 'legacy token' => null]);

test('proxy rejects browser-supplied login state', function (): void {
    $page = $this->sdk->page(loggedIn: true);
    $body = ['logged_in' => false, 'events' => [['request_id' => 'event_1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['js_passed' => true]]]];

    expect(fn () => $this->sdk->forwardEvents($page->token, $body))->toThrow(InvalidArgumentException::class)
        ->and($this->dispatcher->deliveries)->toBe([]);
});

test('collector markup uses the current data-endpoint contract and keeps secrets out', function (): void {
    $page = $this->sdk->page();
    $html = $this->sdk->collector($page, '"><script>alert(1)</script>');
    expect($html)->toContain('data-endpoint="/collect/a1b2c3?page_token=', 'data-botect-sdk')
        ->not->toContain('sk_secret', '"><script>alert');
    expect((new Collector(new Configuration('pk_test')))->render())->toContain('data-endpoint="https://api.botect.ai/v1/events"');
});

test('proxy pins session identity to signed page and preserves batch idempotency', function (): void {
    $page = $this->sdk->page();
    $body = ['session_token' => 'attacker_chosen', 'events' => [['request_id' => 'event_1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['js_passed' => true, 'collector_version' => '1.5.0']]]];
    expect($this->sdk->forwardEvents($page->token, $body, 'batch_1'))->toBeTrue();
    $this->sdk->forwardEvents($page->token, $body, 'batch_1');
    $this->sdk->forwardEvents($page->token, $body, 'batch_2');
    expect($this->dispatcher->deliveries[0]->sessionToken)->toBe($page->sessionToken)
        ->and($this->dispatcher->deliveries[0]->id)->toBe($this->dispatcher->deliveries[1]->id)
        ->and($this->dispatcher->deliveries[2]->id)->not->toBe($this->dispatcher->deliveries[0]->id)
        ->and(json_encode($this->dispatcher->deliveries[0]->payload))->not->toContain('attacker_chosen');
});

test('proxy rejects a page token presented with a different visitor\'s session cookie', function (): void {
    $a = $this->sdk->page();
    $b = $this->sdk->page();
    $body = ['events' => [['request_id' => 'e1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['js_passed' => true]]]];
    expect($this->sdk->forwardEvents($a->token, $body, null, $this->sdk->sessionCookie($a)))->toBeTrue();
    try {
        $this->sdk->forwardEvents($a->token, $body, null, $this->sdk->sessionCookie($b));
        $this->fail('A cached page token presented by another visitor must be rejected.');
    } catch (SessionMismatchException $exception) {
        expect($exception)->toBeInstanceOf(InvalidArgumentException::class)
            ->and($exception->pageId)->toBe($a->id)
            ->and($exception->getMessage())->not->toContain('sess_');
    }
    // Absent, unsigned, or tampered cookies identify nobody and must not block the batch.
    foreach ([null, 'garbage', $this->sdk->sessionCookie($b).'x'] as $cookie) {
        expect($this->sdk->forwardEvents($a->token, $body, null, $cookie))->toBeTrue();
    }
    $sessions = array_unique(array_map(fn ($delivery) => $delivery->sessionToken, $this->dispatcher->deliveries));
    expect($this->dispatcher->deliveries)->toHaveCount(4)->and(array_values($sessions))->toBe([$a->sessionToken]);
});

test('rejects PII and malformed event shapes before they enter the spool', function (array $payload): void {
    $body = ['events' => [['request_id' => 'e1', 'type' => 'snapshot', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => $payload]]];
    expect(fn () => $this->sdk->forwardEvents($this->sdk->page()->token, $body))->toThrow(InvalidArgumentException::class);
    expect($this->dispatcher->deliveries)->toBe([]);
})->with([
    [['email' => 'alice@example.com']], [['languages' => ['alice@example.com']]],
    [['mouse_moves' => -1]], [['pointer_types' => ['keyboard']]], [['plugins' => ['private-device-name']]],
    [['page_path_shape' => '/alice@example.com']], [['mouse_entropy' => 3]],
]);

test('server features are gated until backend support exists', function (): void {
    $sdk = new Botect(new Configuration('pk_test', 'sk_secret'), $this->dispatcher, new ArrayVerdictCache, new FakeTransport);
    expect($sdk->recordPage($sdk->page(), 'GET', '/'))->toBeFalse()
        ->and($sdk->forwardEvents('anything', []))->toBeFalse()->and($this->dispatcher->deliveries)->toBe([]);
});

test('configuration rejects insecure or ambiguous upstream destinations', function (string $url): void {
    expect(fn () => new Configuration('pk_test', apiUrl: $url))->toThrow(InvalidArgumentException::class);
})->with(['http://api.example.com', '//api.example.com', 'https://user:secret@api.example.com', 'https://api.example.com?token=x', 'https://api.example.com/#fragment']);

test('accepts the botect-web collector 1.5.0 contract fixture', function (): void {
    $body = json_decode(file_get_contents(__DIR__.'/../Fixtures/collector-1.5.0.json'), true, 32, JSON_THROW_ON_ERROR);
    $body['site_key'] = 'pk_test';
    $page = $this->sdk->page();
    expect($this->sdk->forwardEvents($page->token, $body))->toBeTrue();
    $payload = $this->dispatcher->deliveries[0]->payload;
    expect($payload['events'])->toHaveCount(3)
        ->and($payload['events'][1]['payload'])->toBe($body['events'][1]['payload'])
        ->and($payload['events'][2]['payload'])->toBe($body['events'][2]['payload'])
        ->and($payload['events'][0]['payload'])->not->toHaveKey('page_path_shape');
});

test('forwards only an explicitly supplied server observation IP', function (): void {
    $page = $this->sdk->page();
    $body = ['events' => [['request_id' => 'e1', 'type' => 'js_probe', 'received_at' => '2026-09-08T00:00:00Z', 'payload' => ['webdriver' => true]]]];
    $this->sdk->forwardEvents($page->token, $body, observedIp: '2001:0db8::1');
    expect($this->dispatcher->deliveries[0]->payload['observed_ip'])->toBe('2001:db8::1');
    $this->sdk->recordPage($page, 'GET', '/', observedIp: '203.0.113.7');
    expect($this->dispatcher->deliveries[1]->payload['observed_ip'])->toBe('203.0.113.7');
    $body['observed_ip'] = '203.0.113.99';
    expect(fn () => $this->sdk->forwardEvents($page->token, $body))->toThrow(InvalidArgumentException::class);
});

test('relay timestamps preserve microseconds, convert to UTC, and do not change batch identity', function (?string $key): void {
    $page = $this->sdk->page();
    $body = json_decode(file_get_contents(__DIR__.'/../Fixtures/collector-1.5.0.json'), true, 32, JSON_THROW_ON_ERROR);
    $body['site_key'] = 'pk_test';
    $legacyEvents = $body['events'];
    foreach ($legacyEvents as &$event) {
        unset($event['payload']['page_path_shape']);
    }
    unset($event);
    $batchKey = $key ?? hash('sha256', json_encode($legacyEvents, JSON_THROW_ON_ERROR));
    $expectedId = hash('sha256', 'forward_events|'.$page->id.'|'.$batchKey);
    $first = new DateTimeImmutable('2026-10-25T08:00:00.123456-04:00');
    $second = new DateTimeImmutable('2026-10-25T12:01:00.654321Z');
    $this->sdk->forwardEvents($page->token, $body, $key, relayedAt: $first);
    foreach ($body['events'] as &$event) {
        $event['sent_at'] = $event['received_at'];
        unset($event['received_at']);
    }
    unset($event);
    $this->sdk->forwardEvents($page->token, $body, $key, relayedAt: $second);
    foreach ($this->dispatcher->deliveries as $index => $delivery) {
        expect($delivery->id)->toBe($expectedId);
        foreach ($delivery->payload['events'] as $eventIndex => $event) {
            expect($event['sent_at'])->toBe($legacyEvents[$eventIndex]['received_at'])
                ->and($event['relayed_at'])->toBe($index === 0 ? '2026-10-25T12:00:00.123456Z' : '2026-10-25T12:01:00.654321Z')
                ->and($event)->not->toHaveKey('received_at');
        }
    }
})->with(['fallback' => null, 'explicit' => 'batch_1']);

test('plain PHP captures relay time before deferred dispatch and sends it unchanged', function (): void {
    $transport = new FakeTransport;
    $transport->result = new Response(204, '');
    $sdk = Botect::create($this->config, transport: $transport);
    $page = $sdk->page();
    $before = new DateTimeImmutable;
    expect($sdk->forwardEvents($page->token, ['events' => [
        ['request_id' => 'e1', 'type' => 'page', 'received_at' => '2026-01-01T00:00:00Z'],
    ]]))->toBeTrue();
    $after = new DateTimeImmutable;
    expect($transport->requests)->toBe([]);
    expect($sdk->sendPending()->sent)->toBe(1);
    $event = json_decode($transport->requests[0]['body'], true, 32, JSON_THROW_ON_ERROR)['events'][0];
    $relay = new DateTimeImmutable($event['relayed_at']);
    expect($event['relayed_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/D')
        ->and($relay >= $before && $relay <= $after)->toBeTrue()
        ->and($event['sent_at'])->toBe('2026-01-01T00:00:00Z');
});

test('server relay timestamps obey inclusive fixed bounds without clamping', function (string $timestamp, bool $accepted): void {
    $body = ['events' => [['request_id' => 'e1', 'type' => 'page', 'sent_at' => '2026-01-01T00:00:00Z']]];
    $page = $this->sdk->page();
    if ($accepted) {
        expect($this->sdk->forwardEvents($page->token, $body, relayedAt: new DateTimeImmutable($timestamp)))->toBeTrue();
        expect(new DateTimeImmutable($this->dispatcher->deliveries[0]->payload['events'][0]['relayed_at']))->toEqual(new DateTimeImmutable($timestamp));
    } else {
        expect(fn () => $this->sdk->forwardEvents($page->token, $body, relayedAt: new DateTimeImmutable($timestamp)))->toThrow(InvalidArgumentException::class)
            ->and($this->dispatcher->deliveries)->toBe([]);
    }
})->with([
    ['1970-01-02T00:00:00Z', true], ['2038-01-18T00:00:00Z', true],
    ['1970-01-01T23:59:59.999999Z', false], ['2038-01-18T00:00:00.000001Z', false],
]);

test('page-report normalization and local shape hashing share the exact same names', function (): void {
    $names = ['HOST', 'X-Excluded', 'Accept', 'Host', 'User-Agent'];
    $this->sdk->recordPage($this->sdk->page(), 'GET', '/', $names);
    $normalized = $this->dispatcher->deliveries[0]->payload['header_names'];
    expect($normalized)->toBe(HeaderSignature::normalize($names))
        ->and(substr(hash('sha256', implode(',', $normalized)), 0, 32))->toBe(HeaderSignature::hash($names));
});

test('legacy calls and failed or inapplicable capture leave the page contract intact', function (): void {
    $page = $this->sdk->page();
    $headers = ['Signature' => 'a=:YQ==:', 'Signature-Agent' => '"https://you.com"', 'Signature-Input' => 'a=("@authority" "signature-agent");tag="web-bot-auth"'];
    $valid = WebBotAuthRequest::capture('GET', 'https', 'site.test', $headers, ['site.test']);
    $headers['Signature-Input'] = 'a=("@authority" "signature-agent" "cookie");tag="web-bot-auth"';
    $invalid = WebBotAuthRequest::capture('GET', 'https', 'site.test', $headers + ['cookie' => 'private'], ['site.test']);
    expect($valid)->not->toBeNull()->and($invalid)->toBeNull()
        ->and($this->sdk->recordPage($page, 'GET', '/', [], '', 0, null, 'Browser'))->toBeTrue()
        ->and($this->sdk->recordPage($page, 'GET', '/', userAgent: 'Browser', webBotAuth: $invalid))->toBeTrue()
        ->and($this->sdk->recordPage($page, 'POST', '/', webBotAuth: $valid))->toBeTrue();
    [$legacy, $fallback, $post] = $this->dispatcher->deliveries;
    expect($legacy->payload)->not->toHaveKey('web_bot_auth')
        ->and($fallback->payload)->toBe($legacy->payload)
        ->and($post->payload)->not->toHaveKey('web_bot_auth');

    $this->sdk->recordPage($page, 'GET', '/', webBotAuth: $valid);
    $body = ['events' => [['request_id' => 'e1', 'type' => 'page', 'received_at' => '2026-09-08T00:00:00Z']]];
    $otherCookie = $this->sdk->sessionCookie($this->sdk->page());
    expect(fn () => $this->sdk->forwardEvents($page->token, $body, null, $otherCookie))->toThrow(SessionMismatchException::class)
        ->and($this->dispatcher->deliveries)->toHaveCount(4);
});

test('plain PHP sends the five evidence fields with object components after delivery', function (string $mode, bool $extra): void {
    $directory = $mode === 'spool' ? sys_get_temp_dir().'/botect-'.bin2hex(random_bytes(8)) : null;
    $transport = new FakeTransport;
    $transport->result = new Response(204, '');
    $sdk = Botect::create($this->config, $directory, $transport, $mode);
    $headers = [
        'Signature' => 'sig2=:YQ==:',
        'Signature-Agent' => '"https://you.com"',
        'Signature-Input' => 'sig2=("@authority" "signature-agent"'.($extra ? ' "accept"' : '').');tag="web-bot-auth"',
        'Accept' => 'text/html',
    ];
    $auth = WebBotAuthRequest::capture('GET', 'https', 'site.test', $headers, ['site.test']);
    try {
        expect($sdk->recordPage($sdk->page(), 'GET', '/', webBotAuth: $auth))->toBeTrue()
            ->and($transport->requests)->toBe([]);
        $result = $mode === 'spool' ? $sdk->flush() : $sdk->sendPending();
        expect($result->sent)->toBe(1);
        $body = json_decode($transport->requests[0]['body'], false, 32, JSON_THROW_ON_ERROR);
        expect($body->schema_version)->toBe(1)
            ->and($body->web_bot_auth)->toEqual((object) [
                'signature' => $headers['Signature'],
                'signature_input' => $headers['Signature-Input'],
                'signature_agent' => $headers['Signature-Agent'],
                'authority' => 'site.test',
                'components' => (object) ($extra ? ['accept' => 'text/html'] : []),
            ])->and($body->web_bot_auth->components)->toBeInstanceOf(stdClass::class);
    } finally {
        if ($directory !== null) {
            (new Filesystem)->deleteDirectory($directory);
        }
    }
})->with(['deferred', 'spool'])->with([true, false]);
