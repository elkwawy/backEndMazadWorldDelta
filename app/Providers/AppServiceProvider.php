<?php

namespace App\Providers;

use App\Models\Client;
use App\Models\Seller;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Schema::defaultStringLength(191);

        // Critical fix C1: the 60/min 'api' rate limiter used to be
        // defined in RouteServiceProvider (deleted - Laravel 12
        // registers routes via withRouting() in bootstrap/app.php).
        // Laravel 12's default 'api' middleware group already
        // includes 'throttle:api'; this is the named limiter that
        // middleware resolves. Same rule as before (60/min, by
        // authenticated user id or IP) - moved here, not duplicated:
        // the middleware group itself is untouched.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Dashboard QA (C2): every unauthenticated auth endpoint
        // used to share ONE throttle bucket - Laravel's guest
        // throttle key is `domain|IP` with no path, so 5 failed
        // /login attempts also locked /forgot-password, /site/* and
        // /seller/* for the same IP. Each endpoint below gets its
        // OWN named limiter (the limiter name is part of the
        // throttle key), with the SAME limits as before (5/min for
        // login / forgot / reset / OTP, 10/min for registers).
        // The authenticated `throttle:60,1` groups and the contact
        // `throttle:3,1` are untouched.
        foreach ([
            'login' => 5,
            'forgot-password' => 5,
            'reset-password' => 5,
            'site-login' => 5,
            'site-register' => 10,
            'site-verify-otp' => 5,
            'site-resend-otp' => 5,
            'site-forgot-password' => 5,
            'site-reset-password' => 5,
            'seller-login' => 5,
            'seller-register' => 10,
            'seller-forgot-password' => 5,
            'seller-reset-password' => 5,
        ] as $name => $attempts) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($attempts)->by($request->ip()));
        }

        // Medium fixes (M28): the password-reset email must link
        // to the FRONTEND (this is an API-only backend - the stock
        // Laravel route('password.reset', ...) does not exist here
        // and would throw when the mail is built). FRONTEND_URL is
        // the real production frontend origin on staging; the
        // fallback is the app URL. The `type` param tells the
        // frontend which reset form to show (admin / client /
        // seller) - the token itself is broker-scoped, so it only
        // ever validates for its own actor type.
        //
        // D5/V1: admin reset emails point at the DASHBOARD app, not
        // the site - the dashboard has its own reset page
        // (/mazedWorld/reset-password) that logs the admin in
        // afterwards, while the site page used to ignore `type` and
        // post every token to the clients broker (400 for admin
        // tokens). The dashboard origin is the FRONTEND_URL entry
        // whose host mentions "dashboard"; if none does, the link
        // falls back to the site page, which routes by `type`
        // since the D5 site fix - so the link still works.
        ResetPassword::createUrlUsing(function ($notifiable, $token) {
            $type = $notifiable instanceof Client
                ? 'client'
                : ($notifiable instanceof Seller ? 'seller' : 'admin');

            // FRONTEND_URL may hold several comma-separated origins
            // for CORS - the site reset link uses the FIRST one.
            $origins = array_values(array_filter(array_map(
                'trim',
                explode(',', (string) config('app.frontend_url', config('app.url')))
            )));
            $site = rtrim($origins[0] ?? config('app.url'), '/');
            $suffix = '?token='.$token
                .'&email='.urlencode($notifiable->getEmailForPasswordReset())
                .'&type='.$type;

            if ($type === 'admin') {
                foreach ($origins as $origin) {
                    if (stripos($origin, 'dashboard') !== false) {
                        return rtrim($origin, '/').'/mazedWorld/reset-password'.$suffix;
                    }
                }
            }

            return $site.'/reset-password'.$suffix;
        });
    }
}
