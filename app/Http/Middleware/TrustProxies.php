<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     *
     * Low fixes (L17): read from config('trustedproxy.proxies'),
     * which is driven by the TRUSTED_PROXIES env var (see
     * config/trustedproxy.php and .env.example). The env read
     * lives in the config file, NOT here - env() outside the
     * config directory returns null once the config is cached,
     * which would silently untrust every proxy. The property
     * itself cannot call config() either (property initialisers
     * must be constant expressions), so proxies() below is the
     * hook. Default is '*' (a trusted load balancer / reverse
     * proxy in front of the app).
     *
     * @var array<int, string>|string|null
     */
    protected $proxies;

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;

    /**
     * Low fixes (L17): the trusted proxies come from
     * config('trustedproxy.proxies') (TRUSTED_PROXIES env var:
     * comma-separated IPs, or '*' for a trusted load balancer /
     * reverse proxy in front of the app). The base class reads
     * this method - and falls back to the same config key when
     * it returns null - so returning the config value here is
     * the env-driven hook without calling env() in middleware.
     *
     * WARNING: '*' trusts the proxy completely - the throttle
     * limits and the security logs then read the client IP from
     * the X-Forwarded-For header the proxy sends. Verify on
     * staging that request()->ip() returns the real client IP,
     * and never set '*' when the app is reachable directly
     * (anyone could then spoof their IP).
     *
     * @return array<int, string>|string|null
     */
    protected function proxies()
    {
        return config('trustedproxy.proxies');
    }
}
