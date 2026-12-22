<?php

declare(strict_types=1);

namespace Botect\Laravel\Facades;

use Botect\CheckResult;
use Botect\Contracts\Dispatcher;
use Botect\Contracts\VerdictCache;
use Botect\Laravel\CheckGuard;
use Botect\Testing\ArrayVerdictCache;
use Botect\Testing\FakeDispatcher;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Botect\Verdict verdict(string $sessionToken, array $context = [], ?bool $loggedIn = null)
 * @method static \Botect\Verdict lookupVerdict(string $sessionToken, array $context = [], ?bool $loggedIn = null)
 * @method static \Botect\AddressListDecision matchAddressList(?\Botect\ClientIp $clientIp, ?bool $loggedIn)
 * @method static bool refreshAddressLists()
 * @method static bool dispatchAddressListRefresh()
 * @method static bool refreshFarmSignatures()
 * @method static bool dispatchFarmSignatureRefresh()
 * @method static \Botect\FarmSignatureDecision matchFarmSignature(string $method, array $headerNames, ?\Botect\ClientIp $clientIp, ?bool $loggedIn, string $userAgent, bool $htmlNavigation, bool $excluded = false)
 * @method static bool loggedIn(string $sessionToken)
 * @method static \Botect\Page page(?string $sessionCookie = null, ?bool $loggedIn = null)
 * @method static bool recordPage(\Botect\Page $page, string $method, string $path, array $headerNames = [], string $acceptLanguage = '', int $durationMs = 0, \Botect\ClientIp|string|null $observedIp = null, string $userAgent = '', ?\Botect\WebBotAuthRequest $webBotAuth = null)
 * @method static \Botect\Admission admit(string $token, string $route, array $context = [])
 * @method static array reportCheckOutcome(string $requestId, string $status)
 * @method static string checkCollector(array $bootstrap, ?\Botect\Page $page = null, ?string $cspNonce = null)
 * @method static string collectorTemplate(?string $cspNonce = null)
 * @method static string collector(?\Botect\Page $page = null, ?string $cspNonce = null)
 * @method static ?string sessionToken(string $cookie)
 *
 * @see \Botect\Botect
 */
final class Botect extends Facade
{
    // Keep sensitive arguments out of Facade::__callStatic's unredacted argument array.
    public static function check(string $event, string $requestId, #[\SensitiveParameter] ?string $email = null,
        #[\SensitiveParameter] ?string $emailDomain = null, ?string $customName = null, bool $emailVerified = false): CheckResult
    {
        return app(CheckGuard::class)->check($event, $requestId, $email, $emailDomain, $customName, $emailVerified);
    }

    public static function fake(): FakeDispatcher
    {
        $fake = new FakeDispatcher;
        self::$app->instance(Dispatcher::class, $fake);
        self::$app->instance(VerdictCache::class, new ArrayVerdictCache);
        self::$app->forgetInstance(\Botect\Botect::class);
        self::clearResolvedInstance(\Botect\Botect::class);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return \Botect\Botect::class;
    }
}
