<?php

declare(strict_types=1);

namespace Botect\Laravel;

use Botect\CheckResult;
use Botect\Configuration;
use Botect\Support\CheckEvent;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A failed check lets the action through, so without this nobody would notice that checks have stopped working.
 * Never receives the email, IP address or request.
 */
final readonly class CheckFailureLogger
{
    private const EVERY_SECONDS = 300;

    /** Answers, not failures. PROOF_REQUIRED asks the visitor's browser to try again. */
    private const ANSWERS = ['CHECK_COMPLETED', 'CHECK_BYPASSED', 'CHECKS_DISABLED', 'PROOF_REQUIRED'];

    public function __construct(private LoggerInterface $logger, private Configuration $configuration, private Cache $cache) {}

    public function log(string $event, CheckResult $result, int $durationMs = 0): void
    {
        if (in_array($result->code, self::ANSWERS, true)) {
            return;
        }
        // The caller chose this text, so it could hold anything.
        $event = in_array($event, CheckEvent::EVENTS, true) ? $event : 'unknown';
        try {
            $key = "botect:check-failed:{$event}:{$result->code}";
            // add() is also false when the cache could not save.
            if (! $this->cache->add($key, true, self::EVERY_SECONDS) && $this->cache->has($key)) {
                return;
            }
        } catch (Throwable) {
            // A cache failure must not suppress the warning.
        }
        try {
            $this->logger->warning('Botect check failed, so the action was allowed without one.', [
                'event' => $event,
                'code' => $result->code,
                'duration_ms' => $durationMs,
                'timeout_ms' => $this->configuration->checkTimeoutMs,
            ]);
        } catch (Throwable) {
            // Logging is best-effort.
        }
    }
}
