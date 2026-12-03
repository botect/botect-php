<?php

declare(strict_types=1);

// Exercise the production autoloader with a guard that fails if any Laravel/Symfony class loads.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Illuminate\\') || str_starts_with($class, 'Symfony\\')) {
        throw new RuntimeException('Core attempted to load a framework class: '.$class);
    }
}, true, true);
require dirname(__DIR__).'/vendor/autoload.php';

use Botect\Actions\VerifyChallengeAction;
use Botect\Botect;
use Botect\ClientIp;
use Botect\Configuration;
use Botect\Contracts\HttpTransport;
use Botect\Http\Response;
use Botect\Support\ChallengePage;
use Botect\Support\ChallengeTokens;

$directory = sys_get_temp_dir().'/botect-plain-'.bin2hex(random_bytes(8));
$transport = new class implements HttpTransport
{
    public int $calls = 0;

    public function send(string $method, string $url, array $headers, ?string $body): Response
    {
        $this->calls++;

        return new Response(200, '{"logged_in":true,"asserted_at":"2026-09-08T00:00:00Z"}');
    }
};
try {
    $sdk = Botect::create(new Configuration('pk_test', 'sk_secret'), $directory, $transport, delivery: 'spool');
    if (! $sdk->loggedIn('sess_test') || $transport->calls !== 0 || ! str_contains($sdk->collector(), 'data-site-key="pk_test"')) {
        throw new RuntimeException('Plain PHP request behavior failed.');
    }
    if ($sdk->flush()->sent !== 1 || $transport->calls !== 1) {
        throw new RuntimeException('Plain PHP worker behavior failed.');
    }
    $simple = Botect::create(new Configuration('pk_simple', 'sk_secret'), transport: $transport);
    if (! $simple->loggedIn('sess_simple') || $transport->calls !== 1 || $simple->sendPending()->sent !== 1 || $transport->calls !== 2) {
        throw new RuntimeException('Default deferred delivery failed.');
    }
    require_once __DIR__.'/AddressListFixtures.php';
    $wire = new AddressListFixtureTransport([['challenge_address', '8.8.8.8', time() + 600]]);
    $config = new Configuration('pk_address', 'sk_address', addressListsEnabled: true);
    $events = [];
    $addresses = Botect::create($config, $directory, $wire, challengeLogger: static function (string $event, array $fields) use (&$events): void {
        $events[] = [$event, $fields];
    });
    $ip = new ClientIp('8.8.8.8', 'request');
    if (! $addresses->refreshAddressLists() || $addresses->matchAddressList($ip, false)->action !== 'challenge') {
        throw new RuntimeException('Plain PHP address publication failed.');
    }
    $page = $addresses->page(loggedIn: false);
    $session = $addresses->sessionToken($addresses->sessionCookie($page));
    $tokens = new ChallengeTokens($config);
    $origin = 'https://example.test';
    $reason = $addresses->matchAddressList($ip, false)->reason;
    $handle = static function (string $method, ?string $pass) use ($addresses, $ip, $reason, $session, $page, $tokens, $origin, $config): array {
        if ($pass !== null && $tokens->hasClearance($pass, $session, $ip, 'Browser', $origin)) {
            return [200, 'application', null];
        }
        if ($method !== 'GET') {
            $addresses->logChallenge('challenge_refused', 'address_list', $ip, $reason);

            return [403, 'Forbidden', null];
        }
        $ticket = $tokens->issue($page, $ip, 'Browser', $origin, '/paid', 'address_list');
        $body = (new ChallengePage)->render($ticket + ['verification_path' => $config->challengePath, 'csp_nonce' => bin2hex(random_bytes(16))]);
        $addresses->logChallenge('challenge_issued', 'address_list', $ip, $reason);

        return [403, $body, $ticket];
    };
    [$status,$html,$ticket] = $handle('GET', null);
    if ($status !== 403 || ! str_contains($html, 'JavaScript') || $handle('POST', null) !== [403, 'Forbidden', null]) {
        throw new RuntimeException('Plain PHP address response failed.');
    }
    // The host has checked same-origin JSON POST and the 4 KiB body limit.
    $proof = ['ticket' => $ticket['ticket'], 'answer' => hash('sha256', 'botect-js-v1:'.$ticket['nonce'])];
    $verified = (new VerifyChallengeAction($tokens))->execute($proof, $session, $ip, 'Browser', $origin);
    if (($verified['source'] ?? null) !== 'address_list' || $handle('POST', $verified['clearance'])[0] !== 200) {
        throw new RuntimeException('Plain PHP signed address clearance failed.');
    }
    $addresses->logChallenge('clearance_issued', $verified['source'], $ip);
    if (array_column($events, 0) !== ['challenge_issued', 'challenge_refused', 'clearance_issued']) {
        throw new RuntimeException('Plain PHP local address events failed.');
    }
    foreach (get_declared_classes() as $class) {
        if (str_starts_with($class, 'Illuminate\\') || str_starts_with($class, 'Symfony\\')) {
            throw new RuntimeException('A framework was loaded: '.$class);
        }
    }
    echo "Plain PHP integration passed without Laravel or Symfony.\n";
} finally {
    if (is_dir($directory)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) {
            $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($directory);
    }
}
