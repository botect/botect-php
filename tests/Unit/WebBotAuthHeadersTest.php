<?php

declare(strict_types=1);

use Botect\WebBotAuthRequest;

function webBotHeaders(string $extra = ''): array
{
    return [
        'Signature' => 'sig2=:'.base64_encode(str_repeat('a', 64)).':',
        'Signature-Input' => 'sig2=("@authority" "signature-agent"'.$extra.');created=1797350400;keyid="'.str_repeat('A', 43).'";alg="ed25519";expires=1797350460;tag="web-bot-auth"',
        'Signature-Agent' => '"https://crawler.exa.ai"',
    ];
}

test('keeps exact fields and only explicitly covered values for either agent form', function (string $agent, string $key): void {
    $headers = webBotHeaders($key.' "@scheme" "@method" "accept-language" "user-agent" "accept-encoding" "accept"');
    $headers['Signature-Agent'] = $agent;
    $headers['Signature-Input'] .= ';nonce="a,;\"b\\\\c"';
    $extra = ['accept-language' => 'en-US, fr;q=0.7', 'user-agent' => 'Café', 'accept-encoding' => 'gzip', 'accept' => ' text/html  '];
    $request = WebBotAuthRequest::capture('GET', 'https', 'WWW.Example.COM:8443', [
        ...$headers, ...array_change_key_case($extra, CASE_UPPER),
        'Authorization' => 'private', 'Cookie' => 'private', 'X-Foo' => 'private',
    ], ['www.example.com']);
    expect($request?->toPayload())->toBe([
        'signature' => $headers['Signature'],
        'signature_input' => $headers['Signature-Input'],
        'signature_agent' => $agent,
        'authority' => 'www.example.com:8443',
        'components' => $extra,
    ]);
})->with([
    ['"https://crawler.exa.ai"', ''],
    ['sig2="https://you.com/"', ''],
    ['sig2="https://you.com"', ';key="sig2"'],
]);

test('rejects unsupported, missing, repeated or ambiguous coverage', function (string $extra): void {
    expect(WebBotAuthRequest::capture('GET', 'https', 'example.com', webBotHeaders($extra) + [
        'cookie' => 'private', 'authorization' => 'private', 'accept' => ['a', 'b'],
        'User-Agent' => 'one', 'user-agent' => 'two',
    ], ['example.com']))->toBeNull();
})->with([' "@path"', ' "@query"', ' "@query-param"', ' "@target-uri"', ' "@request-target"', ' "cookie"', ' "authorization"', ' "x-other"', ' "@authority"', ' "signature-agent"', ' "accept"', ' "user-agent"', ' "accept-language"', ';key="sig2"', ';sf', '"@method"']);

test('requires HTTPS GET and an unambiguous effective authority', function (string $method, string $scheme, string $host): void {
    expect(WebBotAuthRequest::capture($method, $scheme, $host, webBotHeaders(), ['site.test']))->toBeNull();
})->with([
    ['POST', 'https', 'site.test'], ['GET', 'http', 'site.test'], ['GET', 'https', 'user@site.test'],
    ['GET', 'https', 'site.test:0'], ['GET', 'https', 'site.test:65536'], ['GET', 'https', 'site.test/path'],
    ['GET', 'https', "site.test\n"], ['GET', 'https', 'site.test?x'], ['GET', 'https', str_repeat('a.', 126).'b:80'],
]);

test('rejects malformed structured fields and duplicate physical headers', function (string $name, mixed $value): void {
    $headers = webBotHeaders();
    $headers[$name] = $value;
    expect(WebBotAuthRequest::capture('GET', 'https', 'site.test', $headers, ['site.test']))->toBeNull();
})->with([
    ['Signature', ''], ['Signature-Input', " \t"], ['Signature-Agent', ' '],
    ['Signature', null], ['Signature-Input', null], ['Signature-Agent', null],
    ['Signature', 'other=:YQ==:'], ['Signature', 'sig2=:bad_=:'], ['Signature', 'sig2=:YQ==:, sig2=:YQ==:'],
    ['Signature', ['sig2=:YQ==:', 'sig2=:YQ==:']], ['Signature', str_repeat(' ', 1025).webBotHeaders()['Signature']],
    ['Signature-Agent', 'other="https://you.com"'], ['Signature-Agent', '"https://you.com";a=1'],
    ['Signature-Agent', 'sig2="https://you.com", sig3="https://you.com"'],
    ['Signature-Agent', str_repeat(' ', 513).'"https://you.com"'],
    ['Signature-Input', 'sig2=("signature-agent");tag="web-bot-auth"'],
    ['Signature-Input', 'sig2=("@authority");tag="web-bot-auth"'],
    ['Signature-Input', 'sig2=("@authority" "signature-agent");tag="other"'],
    ['Signature-Input', webBotHeaders()['Signature-Input'].';tag="web-bot-auth"'],
    ['Signature-Input', webBotHeaders()['Signature-Input'].';nonce="bad\q"'],
    ['Signature-Input', webBotHeaders()['Signature-Input'].', sig3=()'],
    ['Signature-Input', str_repeat(' ', 4097).webBotHeaders()['Signature-Input']],
]);

test('preserves empty and whitespace-only covered fields', function (string $value): void {
    $headers = webBotHeaders(' "user-agent" "accept" "accept-language" "accept-encoding"');
    $components = ['user-agent' => $value, 'accept' => $value, 'accept-language' => $value, 'accept-encoding' => $value];
    $headers += $components;
    $headers['accept'] = [$value];

    expect(WebBotAuthRequest::capture('GET', 'https', 'site.test', $headers, ['site.test'])?->toPayload()['components'])->toBe($components);
})->with(['', " \t "]);

test('never truncates or repairs a covered field', function (string $value): void {
    expect(WebBotAuthRequest::capture('GET', 'https', 'site.test', webBotHeaders(' "accept"') + ['accept' => $value], ['site.test']))->toBeNull();
})->with(["a\r", "\nb", "a\0", "\x01", "\x7f", "\xc3(", str_repeat('é', 512).'x']);

test('enforces both individual byte ceilings and the encoded JSON ceiling', function (): void {
    $headers = webBotHeaders(' "accept" "user-agent" "accept-language" "accept-encoding"');
    foreach (['Signature' => 1024, 'Signature-Input' => 4096, 'Signature-Agent' => 512] as $key => $size) {
        $headers[$key] = str_pad($headers[$key], $size);
    }
    $headers += ['accept' => [str_repeat('a', 1024)], 'user-agent' => 'a', 'accept-language' => str_repeat('b', 512), 'accept-encoding' => 'gzip'];
    $capture = fn (array $fields) => WebBotAuthRequest::capture('GET', 'https', 'SITE.test:443', $fields, ['site.test'])?->toPayload();
    $payload = $capture($headers);
    expect($payload['authority'])->toBe('site.test');
    $headers['user-agent'] .= str_repeat('a', 8192 - strlen(json_encode($payload)));
    expect(strlen(json_encode($capture($headers))))->toBe(8192);
    $headers['user-agent'] .= 'x';
    expect($capture($headers))->toBeNull();
});

test('host filtering is required and compares normalized names without rewriting evidence', function (string $authority, ?array $hosts, ?string $expected): void {
    $request = WebBotAuthRequest::capture('GET', 'https', $authority, webBotHeaders(), allowedHosts: $hosts);
    expect($request?->toPayload()['authority'])->toBe($expected);
})->with([
    ['other.test', null, null],
    ['site.test', null, null],
    ['other.test', [], null],
    ['x.com', ['*.com'], null],
    ['x.co', ['*.co.'], null],
    ['intranet', ['intranet'], 'intranet'],
    ['x.com', ['com'], null],
    ['WWW.Example.com.:8443', [' www.EXAMPLE.com '], 'www.example.com.:8443'],
    ['example.com:443', ['Example.COM.'], 'example.com'],
    ['www.example.com', ['*.example.com'], 'www.example.com'],
    ['a.b.example.com.', ['*.EXAMPLE.com.'], 'a.b.example.com.'],
    ['example.com', ['*.example.com'], null],
    ['evilexample.com', ['*.example.com'], null],
    ['example.com..', ['example.com'], null],
    ['xn--bcher-kva.test', ['XN--BCHER-KVA.test'], 'xn--bcher-kva.test'],
    ['bücher.test', ['xn--bcher-kva.test'], null],
    ['localhost', ['localhost'], null],
    ['LOCALHOST.:8443', ['localhost.'], null],
]);

test('any malformed host entry rejects the entire list even after a match', function (mixed $entry): void {
    expect(WebBotAuthRequest::capture('GET', 'https', 'site.test', webBotHeaders(), ['site.test', $entry]))->toBeNull();
})->with(['', ' ', null, false, 123, 'bücher.test', 'site.test..', 'a..test', 'https://site.test', 'site.test:443', '*', '*.', '*.com', '*site.test', '*.*.test', 'a.*.test', '*.localhost.', 'bad_name.test']);
