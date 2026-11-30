<?php

/*
|--------------------------------------------------------------------------
| One-time deploy endpoints (InfinityFree)
|--------------------------------------------------------------------------
|
| These values back the token-protected installer and cron routes
| (routes/web.php). They are read from config — never from env()
| directly in the controllers — so they survive `config:cache`,
| which the installer itself runs as its last step.
|
| INSTALL_TOKEN / CRON_TOKEN must be long random strings
| (openssl rand -hex 16). When either is empty the matching
| route answers 404 for every caller: the endpoints simply do
| not exist without a token.
|
| INSTALL_OWNER_* is only read by the one-time installer, which
| creates the first super_admin owner from them (plain password
| — the User model's 'hashed' cast hashes it once).
|
*/

return [
    'install_token' => env('INSTALL_TOKEN'),
    'cron_token' => env('CRON_TOKEN'),
    'owner_name' => env('INSTALL_OWNER_NAME'),
    'owner_email' => env('INSTALL_OWNER_EMAIL'),
    'owner_password' => env('INSTALL_OWNER_PASSWORD'),
];
