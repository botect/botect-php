<?php

declare(strict_types=1);

namespace Botect;

use Botect\Actions\AdmitAction;
use Botect\Actions\AssertLoggedInAction;
use Botect\Actions\CheckAction;
use Botect\Actions\DeliverAction;
use Botect\Actions\ForwardEventsAction;
use Botect\Actions\GetVerdictAction;
use Botect\Actions\MatchAddressListAction;
use Botect\Actions\MatchFarmSignatureAction;
use Botect\Actions\RecordPageAction;
use Botect\Actions\RefreshAddressListsAction;
use Botect\Actions\RefreshFarmSignaturesAction;
use Botect\Actions\ReportCheckOutcomeAction;
use Botect\Contracts\AddressListStore;
use Botect\Contracts\Dispatcher;
use Botect\Contracts\FarmSignatureStore;
use Botect\Contracts\HttpTransport;
use Botect\Contracts\TimeoutAwareTransport;
use Botect\Contracts\VerdictCache;
use Botect\Delivery\DeferredDispatcher;
use Botect\Http\CurlTransport;
use Botect\Storage\FileAddressListStore;
use Botect\Storage\FileFarmSignatureStore;
use Botect\Storage\FileSpool;
use Botect\Storage\FileVerdictCache;
use Botect\Storage\MemoryAddressListStore;
use Botect\Storage\MemoryFarmSignatureStore;
use Botect\Storage\MemoryVerdictCache;
use Botect\Support\IpRangeSet;
use Botect\Support\PageTokens;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Throwable;

final readonly class Botect
{
    private AddressListStore $addressStore;

    private FarmSignatureStore $farmSignatureStore;

    private RefreshFarmSignaturesAction $challengeRefresh;

    public function __construct(public Configuration $configuration, private Dispatcher $dispatcher, private VerdictCache $cache, private HttpTransport $transport,
        ?FarmSignatureStore $farmSignatureStore = null, private ?\Closure $challengeLogger = null, ?AddressListStore $addressListStore = null, private ?\Closure $admissionContext = null,
        private ?\Closure $checkFailed = null)
    {
        $this->addressStore = $addressListStore ?? new MemoryAddressListStore;
        $this->farmSignatureStore = $farmSignatureStore ?? new MemoryFarmSignatureStore;
        $this->challengeRefresh = new RefreshFarmSignaturesAction($configuration, $this->farmSignatureStore);
    }

    public static function create(Configuration $configuration, ?string $storageDirectory = null, ?HttpTransport $transport = null, string $delivery = 'deferred', ?VerdictCache $cache = null, ?FarmSignatureStore $farmSignatureStore = null, ?\Closure $challengeLogger = null, ?AddressListStore $addressListStore = null): self
    {
        if (! in_array($delivery, ['deferred', 'spool'], true)) {
            throw new InvalidArgumentException('Use deferred or spool; Laravel queues are configured through the service provider.');
        }
        if ($delivery === 'spool' && ($storageDirectory === null || trim($storageDirectory) === '')) {
            throw new InvalidArgumentException('File-spool delivery requires a private storage directory.');
        }
        if ($storageDirectory !== null && trim($storageDirectory) === '') {
            throw new InvalidArgumentException('The storage directory must not be empty.');
        }
        $directory = $storageDirectory === null ? null : rtrim($storageDirectory, '/').'/'.$configuration->namespace();
        $cache ??= $directory === null ? new MemoryVerdictCache : new FileVerdictCache($directory.'/cache');
        $transport ??= new CurlTransport($configuration);
        $farmSignatureStore ??= $storageDirectory === null ? new MemoryFarmSignatureStore
            : new FileFarmSignatureStore(rtrim($storageDirectory, '/').'/enforcement/'.$configuration->enforcementScope());
        $addressListStore ??= $storageDirectory === null ? new MemoryAddressListStore : new FileAddressListStore(rtrim($storageDirectory, '/').'/address-lists');
        $action = new DeliverAction(new ApiClient($configuration, $transport), $cache, $configuration, $farmSignatureStore, $addressListStore);
        $dispatcher = $delivery === 'spool'
            ? new FileSpool($directory.'/spool')
            : new DeferredDispatcher($action->execute(...), sendAddressRefresh: $action->executeBefore(...));
        if ($dispatcher instanceof DeferredDispatcher) {
            $dispatcher->registerShutdown();
        }

        return new self($configuration, $dispatcher, $cache, $transport, $farmSignatureStore, $challengeLogger, $addressListStore);
    }

    /** Laravel resolves these fields from the current request, ignoring supplied overrides.
     * @param  array{cookie?:string,ticket?:string,client_ip?:ClientIp,logged_in?:bool}  $context
     */
    public function admit(string $token, string $route, array $context = []): Admission
    {
        try {
            if ($this->admissionContext !== null) {
                $context = ($this->admissionContext)();
                if (($context['token'] ?? null) !== $token) {
                    return Admission::retry();
                }
            }

            return (new AdmitAction($this->configuration, new ApiClient($this->configuration, $this->transport)))->execute($token, $route, $context);
        } catch (Throwable) {
            return Admission::retry();
        }
    }

    /** @param list<string> $headerNames Ordered names from the form-page GET only. */
    public function check(string $event, string $requestId, ?string $sessionToken, ?string $ticketId, string $ip,
        #[\SensitiveParameter] ?string $email = null, #[\SensitiveParameter] ?string $emailDomain = null,
        ?string $customName = null, array $headerNames = [], bool $emailVerified = false): CheckResult
    {
        $started = hrtime(true);
        $result = (new CheckAction(new ApiClient($this->configuration, $this->transport)))->execute(
            $event, $requestId, $sessionToken, $ticketId, $ip, $email, $emailDomain, $customName, $headerNames, $emailVerified);
        if (! $result->available && $this->checkFailed !== null) {
            try {
                ($this->checkFailed)($event, $result, intdiv(hrtime(true) - $started, 1_000_000));
            } catch (Throwable) {
                // Reporting a failure must never change the answer.
            }
        }

        return $result;
    }

    public function reportCheckOutcome(string $requestId, string $status): array
    {
        return (new ReportCheckOutcomeAction(new ApiClient($this->configuration, $this->transport)))->execute($requestId, $status);
    }

    public function matchAddressList(?ClientIp $clientIp, ?bool $loggedIn): AddressListDecision
    {
        try {
            return (new MatchAddressListAction($this->configuration, $this->addressStore))->execute($clientIp, $loggedIn, $this->dispatcher);
        } catch (Throwable) {
            return new AddressListDecision;
        }
    }

    public function refreshAddressLists(): bool
    {
        try {
            return (new RefreshAddressListsAction($this->configuration, $this->addressStore))->blocking(new ApiClient($this->configuration, $this->transport));
        } catch (Throwable) {
            return false;
        }
    }

    public function dispatchAddressListRefresh(): bool
    {
        try {
            return (new RefreshAddressListsAction($this->configuration, $this->addressStore))->dispatch($this->dispatcher);
        } catch (Throwable) {
            return false;
        }
    }

    public function matchFarmSignature(string $method, array $headerNames, ?ClientIp $clientIp, ?bool $loggedIn, string $userAgent, bool $htmlNavigation, bool $excluded = false): FarmSignatureDecision
    {
        try {
            $matcher = new MatchFarmSignatureAction($this->configuration);
            if (! $matcher->eligible($method, $clientIp, $loggedIn, $htmlNavigation, $excluded)) {
                return new FarmSignatureDecision;
            }
            $snapshot = $this->challengeRefresh->snapshot();
            if ($this->challengeRefresh->refreshDue($snapshot)) {
                $this->challengeRefresh->dispatch($this->dispatcher, true);
            }

            return $matcher->execute($snapshot, $method, $headerNames, $clientIp, $loggedIn, $htmlNavigation, $excluded);
        } catch (Throwable) {
            return new FarmSignatureDecision;
        }
    }

    /** Explicit blocking maintenance refresh, using delivery HTTP budgets. */
    public function refreshFarmSignatures(): bool
    {
        try {
            $delivery = $this->challengeRefresh->delivery();
            if ($delivery === null) {
                return false;
            }
            $this->deliver($delivery);

            return $this->challengeRefresh->snapshot()?->usable() ?? false;
        } catch (Throwable) {
            return false;
        }
    }

    public function dispatchFarmSignatureRefresh(): bool
    {
        return $this->challengeRefresh->dispatch($this->dispatcher);
    }

    /** Safe event fields only; call issuance events after local page-report acceptance. */
    public function logChallenge(string $event, string $source, ClientIp $clientIp, ?string $reason = null, ?string $signature = null): void
    {
        try {
            if ($source === 'address_list' && $this->configuration->addressListsEnabled && $this->challengeLogger !== null) {
                $context = ['source' => $source, 'network_prefix' => IpRangeSet::networkPrefix($clientIp->ip)];
                if ($event !== 'clearance_issued') {
                    if (! in_array($event, ['challenge_issued', 'challenge_refused', 'block_issued'], true)
                        || ! in_array($reason, ['block_address', 'challenge_address', 'farm_range'], true)) {
                        return;
                    }
                    $context['reason'] = $reason;
                }
                ($this->challengeLogger)($event, $context);

                return;
            }
            if ($this->challengeLogger === null || ! in_array($event, ['challenge_issued', 'block_issued', 'clearance_issued'], true) || ! in_array($source, ['crowd', 'verdict'], true)) {
                return;
            }
            $context = ['source' => $source, 'network_prefix' => IpRangeSet::networkPrefix($clientIp->ip)];
            if ($event !== 'clearance_issued') {
                $context += ['reason' => $source === 'crowd' ? 'farm_signature' : 'session_verdict', 'signature' => is_string($signature) && preg_match('/^[a-f0-9]{32}$/D', $signature) ? $signature : null];
            }
            ($this->challengeLogger)($event, $context);
        } catch (Throwable) {
        }
    }

    /** Explicit immediate lookup; waits up to the lookup timeout, without retries.
     * @param  array<string, string>  $context
     */
    public function lookupVerdict(string $sessionToken, array $context = [], ?bool $loggedIn = null): Verdict
    {
        try {
            return (new ApiClient($this->configuration, $this->transport))->verdict($sessionToken, $context, $loggedIn);
        } catch (Throwable) {
            return new Verdict;
        }
    }

    /** Explicit lifecycle hook for long-running plain PHP hosts; call after sending the response. */
    public function sendPending(): FlushResult
    {
        if (! $this->dispatcher instanceof DeferredDispatcher) {
            throw new LogicException('sendPending() requires deferred delivery.');
        }

        return $this->dispatcher->drain();
    }

    /** Optional file-cache maintenance; run outside the visitor request path. */
    public function pruneVerdictCache(): int
    {
        return $this->cache instanceof FileVerdictCache ? $this->cache->prune() : 0;
    }

    /** Returns cached evidence or allow, and schedules refresh without a Botect round trip.
     * @param  array<string, string>  $context
     */
    public function verdict(string $sessionToken, array $context = [], ?bool $loggedIn = null): Verdict
    {
        return (new GetVerdictAction($this->configuration, $this->dispatcher, $this->cache))->execute($sessionToken, $context, $loggedIn);
    }

    /** True means accepted by the configured dispatcher, not confirmed by Botect. */
    public function loggedIn(string $sessionToken): bool
    {
        return (new AssertLoggedInAction($this->configuration, $this->dispatcher, $this->cache))->execute($sessionToken);
    }

    public function page(?string $sessionCookie = null, ?bool $loggedIn = null): Page
    {
        return (new PageTokens($this->configuration))->mint($sessionCookie, null, $loggedIn);
    }

    public function sessionCookie(Page $page): string
    {
        return (new PageTokens($this->configuration))->cookie($page);
    }

    public function sessionToken(string $cookie): ?string
    {
        return (new PageTokens($this->configuration))->readCookie($cookie);
    }

    /** @param list<string> $headerNames */
    public function recordPage(Page $page, string $method, string $path, array $headerNames = [], string $acceptLanguage = '', int $durationMs = 0, ClientIp|string|null $observedIp = null, string $userAgent = '', ?WebBotAuthRequest $webBotAuth = null): bool
    {
        return (new RecordPageAction($this->configuration, $this->dispatcher))->execute($page, $method, $path, $headerNames, $acceptLanguage, $durationMs, $observedIp, $userAgent, $webBotAuth);
    }

    /**
     * Forward a browser event batch posted to the local ingest endpoint.
     *
     * `$sessionCookie` is the raw signed session cookie from the visitor's own
     * request. A verified cookie naming a different session than the page
     * token throws SessionMismatchException; null or an unverifiable cookie
     * skips the comparison.
     *
     * `$relayedAt` is a server-captured receipt time; defaults to action entry.
     *
     * @param  array<string, mixed>  $body
     */
    public function forwardEvents(string $pageToken, array $body, ?string $idempotencyKey = null, ?string $sessionCookie = null, ClientIp|string|null $observedIp = null, ?DateTimeImmutable $relayedAt = null): bool
    {
        return (new ForwardEventsAction($this->configuration, $this->dispatcher, new PageTokens($this->configuration)))->execute($pageToken, $body, $idempotencyKey, $sessionCookie, $observedIp, $relayedAt);
    }

    public function checkCollector(array $bootstrap, ?Page $page = null, ?string $cspNonce = null): string
    {
        return (new Collector($this->configuration))->renderCheck($bootstrap, $page, $cspNonce);
    }

    public function collectorTemplate(?string $cspNonce = null): string
    {
        return (new Collector($this->configuration))->template($cspNonce);
    }

    public function collector(?Page $page = null, ?string $cspNonce = null): string
    {
        return (new Collector($this->configuration))->render($page, $cspNonce);
    }

    /**
     * Send one queued or spooled delivery. Runs in a worker where nothing waits
     * on it, so it uses the delivery timeouts rather than the lookup timeouts;
     * deferred delivery keeps the lookup limits because it holds a PHP-FPM
     * worker after the response. A transport that cannot be re-timed keeps the
     * limits it was built with.
     */
    public function deliver(Delivery $delivery): void
    {
        $transport = $delivery->operation !== Operation::RefreshAddressLists && $this->transport instanceof TimeoutAwareTransport
            ? $this->transport->withTimeouts($this->configuration->deliveryConnectTimeoutMs, $this->configuration->deliveryTimeoutMs)
            : $this->transport;
        (new DeliverAction(new ApiClient($this->configuration, $transport), $this->cache, $this->configuration, $this->farmSignatureStore, $this->addressStore))->execute($delivery);
    }

    /** Explicit blocking worker entry point, for cron / CLI only. */
    public function flush(int $limit = 100): FlushResult
    {
        if (! $this->dispatcher instanceof FileSpool) {
            throw new LogicException('flush() requires spool delivery; deferred sends automatically, and queues use their worker.');
        }
        $result = $this->dispatcher->flush($this->deliver(...), $limit);
        $this->pruneVerdictCache();

        return $result;
    }
}
