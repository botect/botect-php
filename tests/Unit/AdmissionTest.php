<?php

declare(strict_types=1);

use Botect\Botect;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Exceptions\DeliveryException;
use Botect\Http\Response;
use Botect\Support\AdmissionProof;
use Botect\Testing\ArrayVerdictCache;
use Botect\Testing\FakeDispatcher;
use Botect\Tests\FakeTransport;

beforeEach(function () {
    $this->config = new Configuration('pk_site', 'sk_secret');
    $this->ip = ClientIp::fromString('2606:4700:4700::1111', 'request');
    $this->http = new FakeTransport;
    $this->sdk = new Botect($this->config, new FakeDispatcher, new ArrayVerdictCache, $this->http);
    $this->data = AdmissionProof::bootstrap($this->config, null, $this->ip);
    $this->token = $this->data['session_token'];
    $this->context = ['cookie' => $this->data['cookie'], 'proof' => $this->data['proof'], 'client_ip' => $this->ip];
});

test('proof uses literal private key, LF separators, packed IPv6 and a half-open minute', function () {
    $proof = $this->data['proof'];
    expect($proof)->toMatch('/^ap1\.[a-f0-9]{32}\.[1-9][0-9]*\.[a-zA-Z0-9_-]{43}$/D');
    [, $id, $issued, $mac] = explode('.', $proof);
    $message = "botect:protected-route:ap1\npk_site\n$id\n$issued\n$this->token\n26064700470000000000000000001111";
    expect($mac)->toBe(rtrim(strtr(base64_encode(hash_hmac('sha256', $message, 'sk_secret', true)), '+/', '-_'), '='));
    $verify = fn (int $offset, string $value) => AdmissionProof::verify($this->config, $this->token, $value, $this->data['cookie'], $this->ip, (int) $issued + $offset);
    expect($verify(-1, $proof))->toBeNull()
        ->and($verify(0, $proof)->id)->toBe($id)
        ->and($verify(59, $proof)->expiresAt)->toBe((int) $issued + 60)
        ->and($verify(60, $proof))->toBeNull();
    foreach (["ap1.$id.0$issued.$mac", "$proof=", "$proof\n", "ap1.$id.$issued.".str_repeat('a', 43), strtoupper($proof)] as $invalid) {
        expect($verify(0, $invalid))->toBeNull();
    }
});

test('missing, inferred, malformed and mismatched evidence never reaches the API', function () {
    $inferred = new ClientIp($this->ip->ip, 'header', true);
    expect(AdmissionProof::bootstrap($this->config, null, $inferred))->toBeNull();
    foreach ([
        ['cookie' => null], ['proof' => ''], ['proof' => []], ['cookie' => $this->data['cookie'].'x'],
        ['cookie' => $this->sdk->sessionCookie($this->sdk->page())], ['client_ip' => $inferred],
        ['client_ip' => '8.8.8.8'], ['client_ip' => new ClientIp('8.8.8.8', 'request')], ['logged_in' => 'true'],
    ] as $override) {
        expect($this->sdk->admit($this->token, 'lyrics', $override + $this->context)->decision)->toBe('retry');
    }
    foreach (['', '../', 'different', str_repeat('a', 129)] as $token) {
        expect($this->sdk->admit($token, 'lyrics', $this->context)->decision)->toBe('retry');
    }
    expect($this->sdk->admit($this->token, '/url', $this->context)->decision)->toBe('retry')
        ->and($this->sdk->admit($this->token, 'lyrics')->retryAfterMs)->toBe(250)
        ->and($this->http->requests)->toBe([]);
});

test('each admission is immediate with a fresh id and independent HTTP limits', function () {
    $this->http->result = new Response(200, '{"decision":"admit","reason":"verified"}');
    $first = $this->sdk->admit($this->token, 'lyrics', $this->context + ['logged_in' => true, 'request_id' => 'browser']);
    $second = $this->sdk->admit($this->token, 'lyrics', $this->context);
    expect($first->decision)->toBe('admit')->and($first->requestId)->toMatch('/^[0-9a-f]{32}$/D')
        ->and($second->requestId)->not->toBe($first->requestId)
        ->and($this->http->timeoutCalls)->toBe([[200, 350], [200, 350]])
        ->and($this->config->timeoutMs)->toBe(1000)
        ->and($this->http->requests)->toHaveCount(2);
    $request = $this->http->requests[0];
    expect($request['method'])->toBe('POST')->and($request['url'])->toBe("https://api.botect.ai/v1/sessions/$this->token/admission")
        ->and($request['headers']['Authorization'])->toBe('Bearer sk_secret')
        ->and(json_decode($request['body'], true))->toBe([
            'route' => 'lyrics', 'ip' => $this->ip->ip, 'logged_in' => true,
            'request_id' => $first->requestId, 'proof_id' => explode('.', $this->data['proof'])[1],
        ]);
});

test('admission retries a transport failure once with the original request', function ($failure, $second, $decision) {
    $this->http->firstFailure = $failure;
    $this->http->result = $second;

    $result = $this->sdk->admit($this->token, 'lyrics', $this->context);

    expect($result->decision)->toBe($decision)
        ->and($this->http->requests)->toHaveCount(2);
    [$first, $retry] = $this->http->requests;
    expect($retry)->toBe($first)
        ->and($result->requestId)->toBe(json_decode($first['body'], true)['request_id']);
})->with([
    [new DeliveryException(true, previous: new RuntimeException('timeout')), new Response(200, '{"decision":"admit","reason":"verified"}'), 'admit'],
    [new RuntimeException('connection reset'), new DeliveryException(true), 'unavailable'],
]);

test('admission maps HTTP responses without retrying', function ($status, $body, $decision, $delay) {
    $this->http->result = new Response($status, $body);
    $result = $this->sdk->admit($this->token, 'lyrics', $this->context);
    expect($result->decision)->toBe($decision)->and($result->retryAfterMs)->toBe($delay)
        ->and($this->http->requests)->toHaveCount(1);
})->with([
    [200, '{"decision":"retry","reason":"proof_spent","retry_after_ms":250}', 'retry', 250],
    [200, '{"decision":"deny","reason":"webdriver"}', 'deny', null],
    [200, '{"decision":"admit","reason":"trusted"}', 'admit', null],
    [200, '{"decision":"admit","reason":"webdriver"}', 'unavailable', null],
    [200, '{', 'unavailable', null],
    [202, '{"decision":"admit","reason":"verified"}', 'unavailable', null],
    [401, '', 'unavailable', null], [402, '', 'unavailable', null],
    [503, '', 'unavailable', null], [408, '', 'unavailable', null],
]);
