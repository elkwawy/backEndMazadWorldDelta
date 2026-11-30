<?php

/*
|--------------------------------------------------------------------------
| Critical fix C1 - Laravel 12 service providers.
|--------------------------------------------------------------------------
|
| In Laravel 11/12 all user-defined service providers are registered
| from THIS file (bootstrap/providers.php). The old config/app.php
| 'providers' array is no longer the registration source, and this
| file did not exist at all - so (most likely) NONE of the app
| providers were loading: AppServiceProvider (Schema default string
| length), AuthServiceProvider (policies) and EventServiceProvider
| (Registered -> SendEmailVerificationNotification) were all dead,
| and in the worst case the application could not boot at all.
|
| RouteServiceProvider is intentionally NOT listed here: routes are
| already registered via withRouting() in bootstrap/app.php, and
| registering it would register every route a second time. The
| provider file itself was deleted (its only remaining job, the
| 60/min 'api' rate limiter, moved to AppServiceProvider::boot()).
| BroadcastServiceProvider stays unregistered as before: the
| broadcasting auth route is registered via withBroadcasting() in
| bootstrap/app.php.
|
*/

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\AuthServiceProvider::class,
    App\Providers\EventServiceProvider::class,
];
