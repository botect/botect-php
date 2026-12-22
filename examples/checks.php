<?php

declare(strict_types=1);

// Save beside botect.php from the README, outside the public directory.
// Include before output on the form page, its submit handler and both SDK routes.
use Botect\ApiClient;
use Botect\ClientIp;
use Botect\Http\CurlTransport;
use Botect\Support\AdmissionTicket;
use Botect\Support\VerifiedProbe;

$botect = require __DIR__.'/botect.php';
$config = $botect->configuration;
$client = ClientIp::fromString($_SERVER['REMOTE_ADDR'] ?? null, ClientIp::SOURCE_REQUEST);
$cookieName = 'botect_server_session';
$cookie = is_string($_COOKIE[$cookieName] ?? null) ? $_COOKIE[$cookieName] : null;
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

header('Cache-Control: private, no-store');
$bootstrap = static function () use ($config, $client, $cookieName, $cookie): ?array {
    $data = AdmissionTicket::bootstrap($config, $cookie, $client);
    if ($data === null) {
        return null;
    }
    setcookie($cookieName, $data['cookie'], [
        'expires' => time() + 30 * 86400, 'path' => '/', 'secure' => true,
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    unset($data['cookie']);

    return $data;
};

if ($path !== $config->checkBootstrapPath && $path !== $config->probePath) {
    return;
}

$reply = static function (int $status, array $body = []): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
};

$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
$site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
if (($site !== null && $site !== 'same-origin')
    || ($origin !== null && $origin !== getenv('APP_ORIGIN'))) {
    $reply(403);
}
if ($path === $config->checkBootstrapPath) {
    if ($method !== 'GET') {
        $reply(405);
    }
    header('Cross-Origin-Resource-Policy: same-origin');
    $data = $bootstrap();
    $reply($data === null ? 503 : 200, $data ?? []);
}
if ($origin === null && $site === null) {
    $reply(403);
}
if ($method !== 'POST' || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    $reply(415);
}
$limit = min(VerifiedProbe::MAX_BYTES, $config->maxBodyBytes);
$raw = file_get_contents('php://input', false, null, 0, $limit + 1);
if ($raw === false || strlen($raw) > $limit) {
    $reply(413);
}
$data = json_decode($raw, false, 8);
if (! is_string($data->session_token ?? null) || ! is_string($data->ticket ?? null)
    || ! VerifiedProbe::valid($data->probe ?? null)) {
    $reply(422);
}
$ticket = AdmissionTicket::verify($config, $data->session_token, $data->ticket, $cookie, $client);
if ($ticket === null) {
    $reply(409);
}
try {
    $api = new ApiClient($config, new CurlTransport($config));
    $accepted = $api->verifiedProbe($data->session_token, [
        'ticket_id' => $ticket->id, 'expires_at' => $ticket->expiresAt, 'ip' => $ticket->ip, 'probe' => $data->probe,
    ]);
} catch (Throwable) {
    $accepted = false;
}
$reply($accepted ? 200 : 503, ['accepted' => $accepted]);
