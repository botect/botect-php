<?php

declare(strict_types=1);

namespace Botect;

use InvalidArgumentException;

final readonly class Configuration
{
    public function __construct(
        public string $siteKey,
        #[\SensitiveParameter] public ?string $privateKey = null,
        public string $apiUrl = 'https://api.botect.ai/v1',
        public string $collectorUrl = 'https://cdn.botect.ai/v1/sdk.js',
        public bool $serverIngestEnabled = false,
        public string $ingestPath = '/_botect/events',
        public int $connectTimeoutMs = 200,
        public int $timeoutMs = 1000,
        public int $verdictTtl = 10,
        public int $pageTokenTtl = 900,
        public int $maxBodyBytes = 262144,
        public int $deliveryConnectTimeoutMs = 1000,
        public int $deliveryTimeoutMs = 5000,
        public bool $farmSignaturesEnabled = false,
        public string $farmSignatureAction = 'observe',
        public string $challengePath = '/_botect/challenge',
        public int $clearanceSeconds = 1800,
        public bool $addressListsEnabled = false,
        public string $addressListBlockAction = 'block',
        public int $admissionTimeoutMs = 350,
        public string $probePath = '/_botect/probe',
        public string $collectorPath = Collector::ASSET,
        public int $checkTimeoutMs = 1500,
        public string $checkBootstrapPath = '/_botect/check-bootstrap',
    ) {
        if (! in_array($addressListBlockAction, ['block', 'challenge'], true) || ($addressListsEnabled && $privateKey === null)) {
            throw new InvalidArgumentException('Invalid address-list block action or missing private key.');
        }
        if (! in_array($farmSignatureAction, ['observe', 'challenge', 'block'], true) || $clearanceSeconds < 60 || $clearanceSeconds > 3600
            || ! preg_match('~^/(?!/)[a-zA-Z0-9/_-]+$~D', $challengePath) || $challengePath === $ingestPath) {
            throw new InvalidArgumentException('Invalid farm signature action, challenge path or clearance lifetime.');
        }
        if ($siteKey === '' || preg_match('/[\x00-\x20\x7f]/', $siteKey)) {
            throw new InvalidArgumentException('A non-empty site key without whitespace is required.');
        }
        if ($privateKey !== null && ($privateKey === '' || preg_match('/[\x00-\x20\x7f]/', $privateKey))) {
            throw new InvalidArgumentException('The private key must not be empty or contain whitespace.');
        }
        foreach ([$apiUrl, $collectorUrl] as $url) {
            $parts = preg_match('/[\x00-\x20\x7f]/', $url) ? false : parse_url($url);
            if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
                throw new InvalidArgumentException('Botect URLs must be absolute HTTPS URLs without credentials, query strings, or fragments.');
            }
        }
        if (! preg_match('~^/(?!/)[a-zA-Z0-9/_-]+$~D', $ingestPath)) {
            throw new InvalidArgumentException('The ingest path must be a local absolute path.');
        }
        self::validateProtectedPaths($collectorPath, $probePath, $ingestPath, $challengePath, $checkBootstrapPath);
        if ($checkTimeoutMs < 1 || $checkTimeoutMs > 10000) {
            throw new InvalidArgumentException('Invalid check timeout.');
        }
        if ($admissionTimeoutMs < 1 || $admissionTimeoutMs > 10000) {
            throw new InvalidArgumentException('Invalid admission timeout.');
        }
        if ($connectTimeoutMs < 1 || $timeoutMs < $connectTimeoutMs || $timeoutMs > 10000 || $deliveryConnectTimeoutMs < 1 || $deliveryTimeoutMs < $deliveryConnectTimeoutMs || $deliveryTimeoutMs > 10000 || $verdictTtl < 1 || $verdictTtl > 60 || $pageTokenTtl < 60 || $pageTokenTtl > 3600 || $maxBodyBytes < 1024 || $maxBodyBytes > 1048576) {
            throw new InvalidArgumentException('Invalid SDK timeout, lifetime, or payload limit.');
        }
        if ($serverIngestEnabled && $privateKey === null) {
            throw new InvalidArgumentException('Server ingest requires a private key.');
        }
    }

    public static function validateProtectedPaths(string $collectorPath, string $probePath, string $ingestPath, string $challengePath, ?string $checkBootstrapPath = null): void
    {
        if ($checkBootstrapPath !== null && (! preg_match('~^/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+$~D', $checkBootstrapPath)
            || in_array($checkBootstrapPath, [$collectorPath, rtrim($probePath, '/'), rtrim($challengePath, '/'), rtrim($ingestPath, '/')], true))) {
            throw new InvalidArgumentException('The check bootstrap path must be a distinct local absolute path.');
        }
        if (! preg_match('~^/(?!/)[a-zA-Z0-9/_-]+$~D', $probePath)
            || in_array(rtrim($probePath, '/'), ['', rtrim($ingestPath, '/'), rtrim($challengePath, '/')], true)) {
            throw new InvalidArgumentException('The probe path must be a distinct local absolute path.');
        }
        if (! preg_match('~^/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*$~D', $collectorPath)
            || in_array($collectorPath, [rtrim($probePath, '/'), rtrim($ingestPath, '/'), rtrim($challengePath, '/')], true)) {
            throw new InvalidArgumentException('The collector path must be a distinct local absolute path.');
        }
    }

    /** The same configuration with different HTTP limits, validated again. */
    public function withTimeouts(int $connectTimeoutMs, int $timeoutMs): self
    {
        return new self($this->siteKey, $this->privateKey, $this->apiUrl, $this->collectorUrl, $this->serverIngestEnabled, $this->ingestPath, $connectTimeoutMs, $timeoutMs, $this->verdictTtl, $this->pageTokenTtl, $this->maxBodyBytes, $this->deliveryConnectTimeoutMs, $this->deliveryTimeoutMs, $this->farmSignaturesEnabled, $this->farmSignatureAction, $this->challengePath, $this->clearanceSeconds, $this->addressListsEnabled, $this->addressListBlockAction, $this->admissionTimeoutMs, $this->probePath, $this->collectorPath, $this->checkTimeoutMs, $this->checkBootstrapPath);
    }

    public function enforcementScope(): string
    {
        return hash('sha256', $this->apiUrl.'|'.$this->siteKey.'|'.hash('sha256', (string) $this->privateKey));
    }

    public function namespace(): string
    {
        return hash('sha256', $this->apiUrl.'|'.$this->siteKey);
    }
}
