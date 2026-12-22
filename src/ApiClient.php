<?php

declare(strict_types=1);

namespace Botect;

use Botect\Contracts\HttpTransport;
use Botect\Contracts\ResponseLimitAwareTransport;
use Botect\Contracts\TimeoutAwareTransport;
use Botect\Exceptions\DeliveryException;
use Botect\Http\Response;
use Botect\Support\AddressListFormat;
use Botect\Support\CheckRequestId;
use Botect\Support\SessionToken;
use Botect\Support\VerifiedProbe;
use Exception;
use InvalidArgumentException;
use Throwable;

final readonly class ApiClient
{
    public function __construct(private Configuration $configuration, private HttpTransport $transport) {}

    /** Blocking HTTP API, used by delivery workers and explicit immediate lookups.
     * @param  array<string, string>  $context
     */
    public function verdict(string $sessionToken, array $context = [], ?bool $loggedIn = null): Verdict
    {
        foreach ($context as $key => $value) {
            if (! in_array($key, ['path', 'ip', 'country', 'ua'], true) || ! is_string($value) || strlen($value) > 2048) {
                throw new InvalidArgumentException('Invalid verdict context.');
            }
        }
        $path = '/sessions/'.SessionToken::validate($sessionToken).'/verdict';
        if ($loggedIn !== null) {
            $context['logged_in'] = $loggedIn ? '1' : '0';
        }
        $query = http_build_query($context, '', '&', PHP_QUERY_RFC3986);
        $data = $this->request('GET', $path.($query === '' ? '' : '?'.$query));
        try {
            return Verdict::fromArray($data);
        } catch (Throwable $exception) {
            throw new DeliveryException(true, previous: $exception);
        }
    }

    /** Fetch raw evidence; status classification precedes JSON decoding. */
    public function farmSignatureList(?string $crawlerDirectoryVersion = null): array
    {
        if ($this->configuration->privateKey === null) {
            throw new DeliveryException(false);
        }
        $transport = $this->transport instanceof ResponseLimitAwareTransport
            ? $this->transport->withResponseLimit(1048576) : $this->transport;
        $query = $crawlerDirectoryVersion === null ? '' : '?'.http_build_query(['crawler_directory_version' => $crawlerDirectoryVersion], '', '&', PHP_QUERY_RFC3986);
        try {
            $response = $transport->send('GET', rtrim($this->configuration->apiUrl, '/').'/farm-signatures'.$query,
                ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->configuration->privateKey, 'User-Agent' => 'botect-sdk-php/0.1'], null);
        } catch (DeliveryException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new DeliveryException(true, previous: $exception);
        }
        if ($response->status !== 200) {
            throw new DeliveryException(($response->status >= 500 && $response->status <= 599) || in_array($response->status, [408, 425, 429], true), $response->status);
        }
        try {
            if (strlen($response->body) > 1048576) {
                throw new \UnexpectedValueException('Farm signature list too large.');
            }
            $data = json_decode($response->body, false, 32, JSON_THROW_ON_ERROR);
            if (! $data instanceof \stdClass) {
                throw new \UnexpectedValueException('Invalid farm signature list.');
            }
            $data = (array) $data;
            if (is_array($data['trusted_ranges'] ?? null)) {
                $data['trusted_ranges'] = array_map(static function ($range): array {
                    if (! $range instanceof \stdClass) {
                        throw new \UnexpectedValueException('Invalid trusted bounds.');
                    }

                    return (array) $range;
                }, $data['trusted_ranges']);
            }

            return $data;
        } catch (Throwable $exception) {
            throw new DeliveryException(false, previous: $exception);
        }
    }

    public function addressListRead(?string $version, ?int $page, int $connectMs, int $totalMs): \stdClass
    {
        if ($this->configuration->privateKey === null || ($version !== null && ! preg_match('/^[a-f0-9]{64}$/D', $version))
            || ($page !== null && ($version === null || $page < 0 || $page > 9999999999))) {
            throw new DeliveryException(false);
        }
        $suffix = $page !== null ? '/'.$version.'/pages/'.$page : ($version === null ? '' : '?known_version='.$version);
        $transport = $this->transport;
        if ($transport instanceof TimeoutAwareTransport) {
            $transport = $transport->withTimeouts($connectMs, $totalMs);
        }
        if ($transport instanceof ResponseLimitAwareTransport) {
            $transport = $transport->withResponseLimit(1048576);
        }
        try {
            $response = $transport->send('GET', rtrim($this->configuration->apiUrl, '/').'/address-lists'.$suffix,
                ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->configuration->privateKey], null);
        } catch (DeliveryException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new DeliveryException(true, previous: $e);
        }
        if ($response->status !== 200) {
            throw new DeliveryException(in_array($response->status, [408, 425, 429], true) || ($response->status >= 500 && $response->status < 600), $response->status);
        }
        AddressListFormat::require(strlen($response->body) <= 1048576);
        $data = json_decode($response->body, false, 32, JSON_THROW_ON_ERROR);
        AddressListFormat::require($data instanceof \stdClass);

        return $data;
    }

    public function addressTimeoutAware(): bool
    {
        return $this->transport instanceof TimeoutAwareTransport;
    }

    public function verifiedProbe(string $token, array $payload): bool
    {
        // The private envelope differs from the browser body, including JSON escaping.
        $probe = (array) ($payload['probe'] ?? []);
        if (isset($probe['check_form']) && strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > VerifiedProbe::MAX_BYTES) {
            throw new DeliveryException(false, 413);
        }
        $data = $this->request('POST', '/sessions/'.SessionToken::validate($token).'/verified-probe', $payload, requireOk: true);

        return $data === ['accepted' => true];
    }

    public function evaluateCheck(#[\SensitiveParameter] array $fields): Response
    {
        return $this->checkRequest('/checks', $fields);
    }

    public function reportCheckOutcome(string $id, string $status): Response
    {
        if (! CheckRequestId::valid($id) || ! in_array($status, ['succeeded', 'failed'], true)) {
            return new Response(422);
        }

        return $this->checkRequest('/checks/'.$id.'/outcome', ['status' => $status]);
    }

    // Never pass Checks through delivery diagnostics or attach a transport exception as a cause.
    private function checkRequest(string $path, #[\SensitiveParameter] array $fields): Response
    {
        if ($this->configuration->privateKey === null) {
            return new Response(401);
        }
        $body = json_encode($fields);
        if ($body === false || strlen($body) > 8192) {
            return new Response($body === false ? 422 : 413);
        }
        $url = rtrim($this->configuration->apiUrl, '/').$path;
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'Authorization' => 'Bearer '.$this->configuration->privateKey, 'User-Agent' => 'botect-sdk-php/0.1'];
        $timeout = $this->configuration->checkTimeoutMs;
        try {
            $transport = $this->transport instanceof TimeoutAwareTransport
                ? $this->transport->withTimeouts(min($timeout, $this->configuration->connectTimeoutMs), $timeout)
                : $this->transport;
            try {
                return $transport->send('POST', $url, $headers, $body);
            } catch (Exception $e) {
                if ($e instanceof DeliveryException && (! $e->retryable || $e->status !== 0)) {
                    return new Response($e->status);
                }

                return $transport->send('POST', $url, $headers, $body);
            }
        } catch (Throwable $e) {
            return new Response($e instanceof DeliveryException ? $e->status : 0);
        }
    }

    public function admission(string $token, array $payload): array
    {
        $timeout = $this->configuration->admissionTimeoutMs;
        $transport = $this->transport instanceof TimeoutAwareTransport
            ? $this->transport->withTimeouts(min($timeout, $this->configuration->connectTimeoutMs), $timeout)
            : $this->transport;

        return (new self($this->configuration, $transport))->request(
            'POST', '/sessions/'.SessionToken::validate($token).'/admission', $payload,
            requireOk: true, retryTransport: true,
        );
    }

    public function loggedIn(string $sessionToken): void
    {
        $data = $this->request('POST', '/sessions/'.SessionToken::validate($sessionToken).'/logged-in');
        if (($data['logged_in'] ?? null) !== true || ! is_string($data['asserted_at'] ?? null)) {
            throw new DeliveryException(true);
        }
    }

    /** @param array<string, mixed> $payload */
    public function serverIngest(Operation $operation, array $payload, string $idempotencyKey): void
    {
        if (! $this->configuration->serverIngestEnabled || ! in_array($operation, [Operation::RecordPage, Operation::ForwardEvents], true)) {
            throw new DeliveryException(false);
        }
        // Associative JSON decoding in the file spool loses the empty object.
        if ($operation === Operation::RecordPage && ($payload['web_bot_auth']['components'] ?? null) === []) {
            $payload['web_bot_auth']['components'] = (object) [];
        }
        $path = $operation === Operation::RecordPage ? '/server/page-hits' : '/server/events';
        $this->request('POST', $path, $payload, $idempotencyKey, true);
    }

    /** @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(
        string $method,
        string $path,
        ?array $payload = null,
        ?string $idempotencyKey = null,
        bool $emptyResponseAllowed = false,
        bool $requireOk = false,
        bool $retryTransport = false,
    ): array {
        if ($this->configuration->privateKey === null) {
            throw new DeliveryException(false);
        }
        $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->configuration->privateKey, 'User-Agent' => 'botect-sdk-php/0.1'];
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        try {
            $url = rtrim($this->configuration->apiUrl, '/').$path;
            $body = $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR);
            try {
                $response = $this->transport->send($method, $url, $headers, $body);
            } catch (Exception $exception) {
                if (! $retryTransport
                    || ($exception instanceof DeliveryException && (! $exception->retryable || $exception->status !== 0))
                ) {
                    throw $exception;
                }
                $response = $this->transport->send($method, $url, $headers, $body);
            }
        } catch (DeliveryException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new DeliveryException(true, previous: $exception);
        }
        if (($requireOk && $response->status !== 200) || $response->status < 200 || $response->status >= 300) {
            $retryable = $response->status >= 500 || in_array($response->status, [408, 425, 429], true)
                || ($response->status === 404 && str_ends_with($path, '/logged-in'));
            $fields = [];
            if ($response->status === 422) {
                $data = json_decode($response->body, false, 32);
                if ($data instanceof \stdClass && ($data->details ?? null) instanceof \stdClass) {
                    $fields = array_keys(get_object_vars($data->details));
                }
            }
            throw new DeliveryException($retryable, $response->status, validationFields: $fields);
        }
        if ($emptyResponseAllowed && trim($response->body) === '') {
            return [];
        }
        try {
            $data = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                throw new DeliveryException(true);
            }

            return $data;
        } catch (Throwable $exception) {
            throw new DeliveryException(true, previous: $exception);
        }
    }
}
