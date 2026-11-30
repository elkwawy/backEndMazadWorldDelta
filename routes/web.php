<?php

use App\Http\Controllers\CronController;
use App\Http\Controllers\InstallController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded via withRouting() in bootstrap/app.php within a group
| which contains the "web" middleware group. Now create something great!
|
*/

// InfinityFree deploy: the welcome route is Route::view (not a
// Closure) so `route:cache` — run by the one-time installer —
// can serialize every route.
Route::view('/', 'welcome');

// InfinityFree deploy: one-time installer + cron entry points.
// Both are token-protected (INSTALL_TOKEN / CRON_TOKEN) and
// answer 404 without a valid token; the installer also disables
// itself after one successful run. See the controllers.
Route::post('/install/{token}', [InstallController::class, 'install']);
Route::get('/cron/schedule/{token}', [CronController::class, 'schedule']);
Route::get('/cron/queue/{token}', [CronController::class, 'queue']);
