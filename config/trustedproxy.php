<?php

// Low fixes (L17): trusted proxies, driven by the
// TRUSTED_PROXIES env var (see .env.example). The env read
// lives HERE, in config, because env() outside the config
// directory returns null once the config is cached - the
// TrustProxies middleware reads this value through config()
// instead. Format: a comma-separated list of proxy IPs /
// CIDR ranges, or '*' (the default) to trust every proxy in
// front of the app. '*' assumes a trusted reverse proxy /
// load balancer in front - staging must verify request()->ip()
// returns the real client IP.
$raw = env('TRUSTED_PROXIES', '*');

if ($raw === null || $raw === '') {
    $proxies = null;
} elseif ($raw === '*') {
    $proxies = '*';
} else {
    $proxies = array_values(array_filter(array_map(
        'trim',
        explode(',', (string) $raw)
    )));
}

return [
    'proxies' => $proxies,
];
