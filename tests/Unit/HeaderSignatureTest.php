<?php

declare(strict_types=1);

use Botect\Support\HeaderSignature;

$fixtures = json_decode(<<<'JSON'
[
  {"case":"ordered","header_names":["host","accept","user-agent"],"normalized":["host","accept","user-agent"],"shape":"c0d7f5f1a627cd7a2a285ebaf4a1ad3c"},
  {"case":"reordered","header_names":["accept","host","user-agent"],"normalized":["accept","host","user-agent"],"shape":"1c8f3b0e29d15c7dd975e89985291ead"},
  {"case":"duplicate","header_names":["host","accept","host","user-agent"],"normalized":["host","accept","user-agent"],"shape":"c0d7f5f1a627cd7a2a285ebaf4a1ad3c"},
  {"case":"mixed-case","header_names":["Host","ACCEPT","User-Agent"],"normalized":["host","accept","user-agent"],"shape":"c0d7f5f1a627cd7a2a285ebaf4a1ad3c"},
  {"case":"excluded","header_names":["Host","X-Forwarded-For","Accept","X-Custom","User-Agent"],"normalized":["host","accept","user-agent"],"shape":"c0d7f5f1a627cd7a2a285ebaf4a1ad3c"},
  {"case":"empty","header_names":[],"normalized":[],"shape":"e3b0c44298fc1c149afbf4c8996fb924"}
]
JSON, true, 32, JSON_THROW_ON_ERROR);

foreach ($fixtures as $fixture) {
    test('shared shape fixture '.$fixture['case'], function () use ($fixture): void {
        expect(HeaderSignature::normalize($fixture['header_names']))->toBe($fixture['normalized'])
            ->and(HeaderSignature::hash($fixture['header_names']))->toBe($fixture['shape']);
    });
}

test('signing fields leave the original eighteen-name fingerprint byte-identical', function (): void {
    $names = ['accept', 'accept-language', 'accept-encoding', 'cache-control', 'connection', 'cookie', 'host', 'pragma', 'referer', 'sec-ch-ua', 'sec-ch-ua-mobile', 'sec-ch-ua-platform', 'sec-fetch-dest', 'sec-fetch-mode', 'sec-fetch-site', 'sec-fetch-user', 'upgrade-insecure-requests', 'user-agent'];
    $signed = ['Signature', ...$names, 'Signature-Agent', 'Signature-Input'];
    expect(HeaderSignature::normalize($signed))->toBe($names)
        ->and(HeaderSignature::hash($signed))->toBe('d37f4ce854f40b91ac0a3dea6ea66dc3');
});
