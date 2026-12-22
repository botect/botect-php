<?php

declare(strict_types=1);

use Botect\Contracts\HttpTransport;
use Botect\Http\Response;
use Botect\Tests\FakeTransport;

beforeEach(function () {
    $this->app->instance(HttpTransport::class, $this->http = new FakeTransport);
    $this->http->result = new Response(200, '{"accepted":true}');
    $this->withCredentials()->withServerVariables(['REMOTE_ADDR' => '8.8.8.8']);
    $fresh = $this->getJson('/_botect/check-bootstrap', ['Sec-Fetch-Site' => 'same-origin'])->assertOk();
    $this->withUnencryptedCookie('botect_server_session', $fresh->getCookie('botect_server_session', false)->getValue());
    $this->bootstrap = $fresh->json();
    $this->probe = [
        'collector_version' => '1.9.0', 'js_passed' => true, 'webdriver' => false, 'headless_ua' => false,
        'headless' => false, 'zero_viewport' => false, 'missing_plugins' => false, 'navigator_anomaly' => false, 'languages' => ['en'],
        'check_form' => ['event' => 'custom', 'custom_name' => 'support_ticket', 'observed_ms' => 3600000,
            'first_interaction_ms' => 0, 'focus' => 10000, 'input' => 0, 'change' => 0, 'pointerdown' => 0, 'keydown' => 0],
        'check_snapshot' => ['collector_version' => '1.9.0', 'total_ms' => 86400000, 'visible_ms' => 12, 'visibility_changes' => 0,
            'mouse_moves' => 0, 'pointer_moves' => 12, 'pointer_types' => ['touch', 'mouse'], 'mouse_entropy' => 0.35,
            'scroll_events' => 0, 'scroll_velocity' => 0, 'scroll_max_depth_pct' => 100, 'click_events' => 0,
            'key_events' => 0, 'first_input_delay_ms' => null, 'time_to_first_input_ms' => null, 'max_touch_points' => 0, 'coarse_pointer' => 1],
    ];
});

test('paired form and snapshot preserve types, nulls, ordering and the verified envelope', function () {
    $probe = $this->probe;
    $probe['languages'] = array_fill(0, 8, str_repeat('😀', 64));
    $this->postJson('/_botect/probe', $this->bootstrap + ['probe' => $probe])->assertOk();
    $sent = $this->http->requests[0]['body'];
    expect(strlen($sent))->toBeLessThanOrEqual(16384)->and(json_decode($sent, true)['probe'])->toBe($probe);
    unset($probe['check_form']['custom_name']);
    $probe['check_form']['event'] = 'signup';
    $probe['check_form']['first_interaction_ms'] = null;
    $probe['check_form']['focus'] = 0;
    $probe['check_snapshot']['mouse_entropy'] = null;
    $this->postJson('/_botect/probe', $this->bootstrap + ['probe' => $probe])->assertOk();
});

test('extended probes reject incomplete, extra and mistyped evidence before sending', function () {
    foreach (['check_form', 'check_snapshot', 'check_form.input', 'check_snapshot.key_events', 'check_form.first_interaction_ms'] as $key) {
        $probe = $this->probe;
        data_forget($probe, $key);
        $this->postJson('/_botect/probe', $this->bootstrap + ['probe' => $probe])->assertUnprocessable();
    }
    foreach ([
        ['check_snapshot', []], ['check_form', null], ['unexpected', true], ['check_form.custom_name', 'login'],
        ['check_form.event', 'signup'], ['check_form.email', 'forbidden'], ['check_form.observed_ms', 3600001],
        ['check_form.focus', 10001], ['check_form.focus', 0], ['check_form.first_interaction_ms', null],
        ['check_form.first_interaction_ms', 3600001], ['check_form.input', '1'], ['check_form.keydown', -1],
        ['languages', ['email@example.org']], ['check_snapshot.collector_version', '1.8.0'], ['check_snapshot.pointer_types', (object) []],
        ['check_snapshot.pointer_types', ['keyboard']], ['check_snapshot.pointer_types', ['mouse', 'touch', 'pen', 'touch']],
        ['check_snapshot.page_path_shape', '/'], ['check_snapshot.mouse_entropy', 1.01], ['check_snapshot.total_ms', 86400001],
        ['check_snapshot.first_input_delay_ms', ''], ['check_snapshot.scroll_max_depth_pct', 101],
        ['check_snapshot.key_events', null], ['check_snapshot.coarse_pointer', true], ['check_snapshot.mouse_moves', '12'],
    ] as [$key, $value]) {
        $probe = $this->probe;
        data_set($probe, $key, $value);
        $this->postJson('/_botect/probe', $this->bootstrap + ['probe' => $probe])->assertUnprocessable();
    }
    expect($this->http->requests)->toBe([]);
});

test('only extended probes acquire the 16 KiB envelope limit', function () {
    $body = $this->bootstrap + ['probe' => $this->probe, 'padding' => str_repeat(' ', 16384)];
    $this->postJson('/_botect/probe', $body)->assertStatus(413);
    unset($body['probe']['check_form'], $body['probe']['check_snapshot']);
    $this->postJson('/_botect/probe', $body)->assertOk();
    expect($this->http->requests)->toHaveCount(1);
});
