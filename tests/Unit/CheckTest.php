<?php

declare(strict_types=1);

use Botect\Botect;
use Botect\Configuration;
use Botect\Contracts\HttpTransport;
use Botect\Exceptions\DeliveryException;
use Botect\Http\Response;
use Botect\Support\CheckRequestId;
use Botect\Testing\ArrayVerdictCache;
use Botect\Testing\FakeDispatcher;
use Botect\Tests\FakeTransport;

beforeEach(function () {
    $this->contract = json_decode(file_get_contents(__DIR__.'/../Fixtures/checks-contract.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->input = $this->contract['request'];
    $this->id = $this->input['request_id'];
    $this->sdk = new Botect(new Configuration('site', 'private', admissionTimeoutMs: 81),
        $this->dispatcher = new FakeDispatcher, $this->cache = new ArrayVerdictCache, $this->http = new FakeTransport);
});

test('each contract response preserves its fields and the exact request', function () {
    foreach ($this->contract['responses'] as $example) {
        $this->http->result = new Response($example['status'], json_encode($example['body']));
        $result = $this->sdk->check('signup', $this->id, $this->input['session_token'], $this->input['ticket_id'],
            $this->input['ip'], emailDomain: 'example.org');
        foreach ($example['body'] as $field => $value) {
            $property = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $field))));
            expect($result->$property)->toBe($value);
        }
        expect($this->http->requests)->toHaveCount(1);
        $sent = array_pop($this->http->requests);
        expect($sent['method'])->toBe('POST')->and($sent['url'])->toBe('https://api.botect.ai/v1/checks')
            ->and($sent['headers']['User-Agent'])->toBe('botect-sdk-php/0.1')
            ->and($sent['headers']['Authorization'])->toBe('Bearer private')
            ->and(json_decode($sent['body'], true))->toBe($this->input);
    }
    expect($this->dispatcher->deliveries)->toBe([])->and(array_unique(array_column($this->http->timeoutCalls, 1)))->toBe([1500]);
});

test('IDs carry Unix milliseconds and fresh randomness', function () {
    $now = (int) (microtime(true) * 1000);
    $id = CheckRequestId::generate();
    expect($id)->toMatch('/^[0-9a-f]{32}$/D')->not->toBe(CheckRequestId::generate())
        ->and(hexdec(substr($id, 0, 12)))->toBeBetween($now, (int) (microtime(true) * 1000));
});

test('only transport failures retry with the identical full body and explicit id', function () {
    $this->http->firstFailure = new DeliveryException(true);
    $this->http->result = new RuntimeException('reset');
    $result = $this->sdk->check('custom', $this->id, null, null, '8.8.8.8', 'visitor@example.org',
        customName: 'support_ticket', headerNames: ['accept', 'host'], emailVerified: true);
    expect($result->available)->toBeFalse()->and($result->checksUsed)->toBeNull()
        ->and($result->action)->toBe('allow')->and($result->commitment)->toBe('unknown')
        ->and($this->http->requests)->toHaveCount(2)->and($this->http->requests[1])->toBe($this->http->requests[0])
        ->and(json_decode($this->http->requests[0]['body'], true))->toBe([
            'request_id' => $this->id, 'event' => 'custom', 'session_token' => null, 'ticket_id' => null,
            'ip' => '8.8.8.8', 'custom_name' => 'support_ticket', 'header_names' => ['accept', 'host'],
            'email' => 'visitor@example.org', 'email_verified' => true,
        ]);
});

test('transport exceptions, debug output, trace arguments, queue and cache cannot expose the email', function () {
    $http = new class implements HttpTransport
    {
        public string $trace = '';

        public bool $received = false;

        public function send(string $method, string $url, array $headers, #[SensitiveParameter] ?string $body): Response
        {
            $this->received = isset(json_decode($body)->email);
            $this->trace = print_r(debug_backtrace(0, 5), true);

            throw new RuntimeException($body);
        }
    };
    $sdk = new Botect($this->sdk->configuration, $this->dispatcher, $this->cache, $http);
    $secret = 'private+test@example.org';
    $before = serialize($this->cache);
    $result = $sdk->check('signup', $this->id, null, null, '8.8.8.8', $secret);
    expect($http->received)->toBeTrue()->and($result->available)->toBeFalse()
        ->and($http->trace)->toContain('SensitiveParameterValue')->not->toContain($secret)
        ->and(print_r([$sdk, $result], true))->not->toContain($secret)
        ->and($this->dispatcher->deliveries)->toBe([])->and(serialize($this->cache))->toBe($before);
});

test('malformed or mismatched responses never enforce or reflect input', function () {
    $base = $this->contract['responses']['refuse']['body'];
    $base['mode'] = 'enforce';
    $base['action'] = 'refuse';
    $this->http->result = new Response(200, json_encode($base));
    expect($this->sdk->check('signup', $this->id, null, null, '8.8.8.8')->action)->toBe('refuse');
    foreach ([['request_id' => 'bad'], ['event' => 'login'], ['signals' => (object) []], ['signals' => [null]],
        ['signals' => [['code' => 'private@example.org'] + $base['signals'][0]]], ['reason' => 'private@example.org'],
        ['action' => 'allow'], ['mode' => 'observe'], ['checks_used' => true], ['points' => '0'], ['available' => 1]] as $change) {
        $this->http->result = new Response(200, json_encode($change + $base));
        $result = $this->sdk->check('signup', $this->id, null, null, '8.8.8.8', 'private@example.org');
        expect($result->available)->toBeFalse()->and($result->action)->toBe('allow')->and($result->decision)->toBeNull()
            ->and(serialize($result))->not->toContain('private@example.org');
    }
});

test('invalid input and credentials are distinct from outages', function () {
    foreach ([['customName' => 'login'], ['customName' => 'x'], ['emailVerified' => true],
        ['email' => 'a@b.com', 'emailDomain' => 'b.com'], ['headerNames' => ['cookie', 'cookie']],
        ['headerNames' => ['Authorization']], ['email' => 'bad']] as $params) {
        expect($this->sdk->check('login', $this->id, null, null, '8.8.8.8', ...$params)->code)->toBe('INVALID_PAYLOAD');
    }
    expect($this->sdk->check('custom', $this->id, null, null, '8.8.8.8', customName: 'order')->code)->toBe('INVALID_PAYLOAD')
        ->and($this->sdk->check('other', $this->id, null, null, '8.8.8.8')->code)->toBe('UNKNOWN_CHECK_EVENT')
        ->and($this->sdk->check('login', 'x', null, null, '8.8.8.8')->code)->toBe('INVALID_PAYLOAD')
        ->and($this->http->requests)->toBe([]);
    foreach ([401 => 'UNAUTHENTICATED', 422 => 'INVALID_PAYLOAD', 429 => 'RATE_LIMITED', 500 => 'CHECK_UNAVAILABLE', 200 => 'CHECK_UNAVAILABLE'] as $status => $code) {
        $this->http->result = new Response($status, '{');
        expect($this->sdk->check('login', $this->id, null, null, '8.8.8.8')->code)->toBe($code);
    }
    expect($this->http->requests)->toHaveCount(5);
});

test('proof recovery is caller driven and the original request id survives', function () {
    $proof = $this->contract['responses']['proof_required']['body'];
    $this->http->result = new Response(409, json_encode(['mode' => 'observe', 'action' => 'allow'] + $proof));
    $first = $this->sdk->check('signup', $this->id, null, null, '8.8.8.8');
    expect($first->code)->toBe('PROOF_REQUIRED')->and($first->action)->toBe('allow')
        ->and($this->http->requests)->toHaveCount(1);
    $this->http->result = new Response(200, json_encode($this->contract['responses']['allow']['body']));
    $next = $this->sdk->check('signup', $this->id, 'visitor_token_1', $this->input['ticket_id'], '8.8.8.8');
    expect($next->requestId)->toBe($first->requestId)->and($next->available)->toBeTrue()
        ->and($this->http->requests)->toHaveCount(2);
});

test('collector escapes untrusted markup and omits the signed cookie', function () {
    $tag = $this->sdk->checkCollector(['session_token' => 'test', 'ticket' => '"><script>&', 'cookie' => 'do-not-render']);
    expect($tag)->not->toContain('do-not-render', '"><script>')->toContain('&lt;script&gt;&amp;');
    preg_match('/data-bootstrap="([^"]+)"/', $tag, $matches);
    expect(json_decode(htmlspecialchars_decode($matches[1], ENT_QUOTES), true))->toBe(['session_token' => 'test', 'ticket' => '"><script>&']);
});

test('additive response fields and opaque signal labels preserve enforced decisions', function () {
    $body = ['mode' => 'enforce', 'action' => 'refuse', 'region' => 'eu'] + $this->contract['responses']['refuse']['body'];
    $body['signals'][0] = ['family' => 'Device.v2', 'strength' => 'new-level', 'suppression' => 'future rule',
        'extra' => 'secret@example.org'] + $body['signals'][0];
    $body['points'] = 99;
    $this->http->result = new Response(200, json_encode($body));
    $result = $this->sdk->check('signup', $this->id, null, null, '8.8.8.8');
    expect($result->code)->toBe('CHECK_COMPLETED')->and($result->action)->toBe('refuse')
        ->and($result->points)->toBe(99)->and($result->signals[0])->toMatchArray([
            'family' => 'Device.v2', 'strength' => 'new-level', 'suppression' => 'future rule',
        ])->and(serialize($result))->not->toContain('secret@example.org');

    foreach (array_keys($body) as $field) {
        if ($field === 'region') {
            continue;
        }
        $invalid = $body;
        unset($invalid[$field]);
        $this->http->result = new Response(200, json_encode($invalid));
        expect($this->sdk->check('signup', $this->id, null, null, '8.8.8.8')->code)->toBe('CHECK_UNAVAILABLE');
    }

    $proof = $this->contract['responses']['proof_required']['body'];
    $this->http->result = new Response(409, json_encode(['reason' => 'fresh-proof.v2', 'region' => 'eu', 'points' => []] + $proof));
    $result = $this->sdk->check('signup', $this->id, null, null, '8.8.8.8');
    expect($result->action)->toBe('challenge')->and($result->reason)->toBe('fresh-proof.v2')->and($result->points)->toBeNull();
});
