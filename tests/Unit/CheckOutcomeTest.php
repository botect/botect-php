<?php

declare(strict_types=1);

use Botect\Botect;
use Botect\Configuration;
use Botect\Http\Response;
use Botect\Testing\ArrayVerdictCache;
use Botect\Testing\FakeDispatcher;
use Botect\Tests\FakeTransport;

test('outcome uses the same ID and just the status, and replays an identical request once', function (string $status) {
    $outcome = json_decode(file_get_contents(__DIR__.'/../Fixtures/checks-contract.json'), true)['outcome'];
    $id = $outcome['response']['request_id'];
    $sdk = new Botect(new Configuration('site', 'private', checkTimeoutMs: 120), $dispatcher = new FakeDispatcher, new ArrayVerdictCache, $http = new FakeTransport);
    $expected = ['status' => $status] + $outcome['response'];
    $http->result = new Response(200, json_encode($expected));
    $http->firstFailure = new RuntimeException;
    expect($sdk->reportCheckOutcome($id, $status))->toBe($expected)
        ->and($http->requests)->toHaveCount(2)->and($http->requests[0])->toBe($http->requests[1])
        ->and($http->requests[0]['headers']['User-Agent'])->toBe('botect-sdk-php/0.1')
        ->and($http->requests[0]['url'])->toBe('https://api.botect.ai'.$outcome['path'])
        ->and($http->requests[0]['body'])->toBe(json_encode(['status' => $status]))
        ->and($http->timeoutCalls)->toBe([[120, 120]])->and($dispatcher->deliveries)->toBe([]);
    foreach (['OUTCOME_CONFLICT', 'OUTCOME_EXPIRED', 'OUTCOME_NOT_ELIGIBLE', 'CHECK_NOT_FOUND'] as $code) {
        $http->result = new Response($code === 'CHECK_NOT_FOUND' ? 404 : 409, json_encode(['code' => $code]));
        expect($sdk->reportCheckOutcome($id, $status)['code'])->toBe($code);
    }
    $http->result = new Response(200, json_encode($expected + ['email' => 'secret@example.org']));
    expect($sdk->reportCheckOutcome($id, $status))->toBe($expected);
    unset($expected['custom_name']);
    $http->result = new Response(200, json_encode($expected + ['region' => 'eu']));
    expect($sdk->reportCheckOutcome($id, $status))->toBe(['code' => 'CHECK_UNAVAILABLE', 'available' => false])
        ->and($sdk->reportCheckOutcome('../', $status)['code'])->toBe('INVALID_PAYLOAD')
        ->and($sdk->reportCheckOutcome($id, 'pending')['code'])->toBe('INVALID_PAYLOAD')
        ->and($http->requests)->toHaveCount(8);
})->with(['succeeded', 'failed']);
