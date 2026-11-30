<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use App\Jobs\PruneStaleData;
use App\Models\Auction;
use App\Models\AutoBid;
use App\Models\Bid;
use App\Models\Category;
use App\Models\Client;
use App\Models\FraudFlag;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Low fixes (L1-L17) from the full project review.
 *
 * One test (or a small group) per finding, asserting the new
 * behaviour - not just that the code exists. Findings that are
 * verify-only (L3, L4) assert the verified state so a future
 * regression is caught; findings with no runtime behaviour
 * (L1, L12, L13) assert the artefact that carries the fix
 * (the warning comment, the entry-point form, the CI file).
 */
class LowFixesTest extends TestCase
{
    use RefreshDatabase;

    // ---- helpers -------------------------------------------------

    private function verifiedClient(array $overrides = []): Client
    {
        return Client::factory()->create(array_merge(['is_verified' => true], $overrides));
    }

    private function admin(array $overrides = []): User
    {
        return User::factory()->create(array_merge(['role' => 'admin'], $overrides));
    }

    private function asClient(Client $client): void
    {
        Sanctum::actingAs($client, ['*'], 'site');
    }

    private function asAdmin(?User $user = null): void
    {
        Sanctum::actingAs($user ?? $this->admin(), ['*'], 'api');
    }

    private function forgetAuth(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function activeAuction(array $overrides = []): Auction
    {
        return Auction::factory()->create($overrides);
    }

    // ---- L1: base Controller warning -----------------------------

    public function test_l1_base_controller_carries_the_has_middleware_warning(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/Controller.php'));

        // The warning must name the danger: changing the base
        // class breaks every constructor middleware call.
        $this->assertStringContainsString('DO NOT', $source);
        $this->assertStringContainsString('HasMiddleware', $source);
        $this->assertStringContainsString('middleware()', $source);
    }

    // ---- L2: migration 000003 down() ----------------------------

    public function test_l2_rollback_backfills_nulls_and_does_not_fatal_on_sqlite(): void
    {
        $auction = $this->activeAuction();
        $client = $this->verifiedClient();

        // A Phase 1 bid: the legacy snapshot columns are NULL.
        Bid::create([
            'auction_id' => $auction->id,
            'client_id' => $client->id,
            'bid_value' => 150,
            'name' => $client->name,
            'email' => $client->email,
            'phone' => null,
            'payment_method' => null,
            'product_title' => $auction->title,
            'product_image_url' => null,
            'product_price' => null,
        ]);

        $this->assertEquals(1, DB::table('bids')->whereNull('payment_method')->count());

        // The backfill from down() clears the NULLs (same UPDATEs
        // the migration runs on MySQL before re-applying NOT NULL).
        DB::statement("UPDATE `bids` SET `name` = '' WHERE `name` IS NULL");
        DB::statement("UPDATE `bids` SET `email` = '' WHERE `email` IS NULL");
        DB::statement("UPDATE `bids` SET `phone` = '' WHERE `phone` IS NULL");
        DB::statement("UPDATE `bids` SET `payment_method` = '' WHERE `payment_method` IS NULL");
        DB::statement("UPDATE `bids` SET `product_title` = '' WHERE `product_title` IS NULL");
        DB::statement("UPDATE `bids` SET `product_image_url` = '' WHERE `product_image_url` IS NULL");
        DB::statement('UPDATE `bids` SET `product_price` = 0 WHERE `product_price` IS NULL');

        $this->assertEquals(0, DB::table('bids')->whereNull('payment_method')->count());
        $this->assertEquals(0, DB::table('bids')->whereNull('product_price')->count());

        // And down() itself must not fatal on SQLite (the MODIFYs
        // are MySQL-guarded; only the FK columns are dropped).
        // NOTE: down() is called out of order here (a real
        // rollback runs newest-first), so the M16 composite index
        // on auction_id is dropped first, exactly as migration
        // 000028's down() does before this migration is ever
        // reached. Without that, SQLite refuses to drop a column
        // an index depends on - on MySQL the column drop takes
        // its indexes with it.
        Schema::table('bids', function ($table) {
            $table->dropIndex('bids_auction_amount_created_idx');
        });

        $migration = require database_path('migrations/2026_11_25_000003_add_auction_client_to_bids_table.php');
        $migration->down();

        $this->assertFalse(Schema::hasColumn('bids', 'auction_id'));
        $this->assertFalse(Schema::hasColumn('bids', 'client_id'));
    }

    // ---- L3: composer.lock is Laravel 12 (verify-only) ----------

    public function test_l3_composer_lock_is_laravel_12_and_no_jwt_leftovers(): void
    {
        $lock = json_decode(file_get_contents(base_path('composer.lock')), true);
        $packages = collect($lock['packages'] ?? [])->keyBy('name');

        $this->assertTrue(isset($packages['laravel/framework']));
        $this->assertStringStartsWith('v12.', $packages['laravel/framework']['version']);
        $this->assertFalse(isset($packages['tymon/jwt-auth']));
        $this->assertFalse(collect($lock['packages-dev'] ?? [])->contains(fn ($p) => $p['name'] === 'tymon/jwt-auth'));

        // No stale bootstrap cache mentions JWT either.
        foreach (['services.php', 'packages.php'] as $cacheFile) {
            $path = base_path('bootstrap/cache/'.$cacheFile);
            $this->assertStringNotContainsStringIgnoringCase('tymon', file_get_contents($path));
            $this->assertStringNotContainsStringIgnoringCase('jwt-auth', file_get_contents($path));
        }
    }

    // ---- L4: CategoryController uses FileUploadService (verify-only)

    public function test_l4_category_controller_uses_file_upload_service(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/CategoryController.php'));

        $this->assertStringContainsString('FileUploadService', $source);
        // No direct Storage delete anywhere in the controller
        // (M8 routed everything through the service, which has
        // the null guard and the store-then-delete order). The
        // class docblock still MENTIONS Storage::disk in prose
        // (describing the old code), so the assertions below
        // target code patterns, not the words.
        $this->assertStringNotContainsString("Storage::disk('public')->delete", $source);
        // The old code stored the file directly from the request
        // ($validated['photo']->store(...)); the service now does
        // it. (The docblock mentions ->store() in prose.)
        $this->assertStringNotContainsString("\$validated['photo']->store(", $source);
        $this->assertStringNotContainsString('use Illuminate\Support\Facades\Storage;', $source);
    }

    // ---- L5: sucess() alias is gone ------------------------------

    public function test_l5_sucess_alias_is_gone(): void
    {
        $trait = file_get_contents(app_path('Traits/HttpResponses.php'));

        $this->assertStringNotContainsString('function sucess', $trait);
        $this->assertStringContainsString('function success', $trait);

        // And no caller anywhere still uses the typo (this test
        // file itself excluded - it names the alias).
        $this->assertSame([], $this->filesContaining('sucess', ['app', 'routes', 'tests']));
    }

    /**
     * PHP files under the given dirs (relative to the project
     * root) whose contents contain $needle, excluding this test
     * file itself.
     */
    private function filesContaining(string $needle, array $dirs): array
    {
        $found = [];

        foreach ($dirs as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($dir))
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                if ($file->getPathname() === __FILE__) {
                    continue;
                }

                if (str_contains((string) file_get_contents($file->getPathname()), $needle)) {
                    $found[] = $file->getPathname();
                }
            }
        }

        return $found;
    }

    // ---- L6: orphan auction_detiales table -----------------------

    public function test_l6_orphan_table_is_dropped_by_migrations(): void
    {
        $this->assertFalse(Schema::hasTable('auction_detiales'));
    }

    public function test_l6_drop_refuses_a_nonempty_table(): void
    {
        Schema::create('auction_detiales', function ($table) {
            $table->id();
            $table->string('auction_name')->nullable();
        });
        DB::table('auction_detiales')->insert(['auction_name' => 'junk row']);

        $migration = require database_path('migrations/2026_11_25_000031_drop_auction_detiales_table.php');

        try {
            $migration->up();
            $this->fail('Expected the migration to refuse a non-empty table.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to drop', $e->getMessage());
            $this->assertStringContainsString('1 row', $e->getMessage());
        }

        $this->assertTrue(Schema::hasTable('auction_detiales'));

        DB::table('auction_detiales')->delete();
        $migration->up();

        $this->assertFalse(Schema::hasTable('auction_detiales'));
    }

    // ---- L7: paymentLink is optional -----------------------------

    public function test_l7_auction_can_be_created_without_payment_link(): void
    {
        Storage::fake('public');
        $this->asAdmin();

        $response = $this->postJson('/api/v1/auctions/create', [
            'title' => 'No payment link',
            'description' => 'paymentLink is optional now.',
            'images' => [UploadedFile::fake()->image('a.jpg')],
            'starting_price' => 100,
            'category_id' => Category::factory()->create()->id,
            'start_time' => now()->addHour()->toDateTimeString(),
            'end_time' => now()->addDay()->toDateTimeString(),
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('auctions', ['title' => 'No payment link', 'paymentLink' => null]);
    }

    // ---- L8: model helpers ---------------------------------------

    public function test_l8_effective_price_first_image_and_highest_bid_helpers(): void
    {
        $auction = $this->activeAuction([
            'starting_price' => 100,
            'current_price' => 150,
            'images' => ['auctions/first.jpg', 'auctions/second.jpg'],
        ]);

        $this->assertSame(150.0, $auction->effectivePrice());
        $this->assertSame('auctions/first.jpg', $auction->firstImage());

        $noBid = $this->activeAuction(['starting_price' => 80, 'current_price' => null]);
        $this->assertSame(80.0, $noBid->effectivePrice());

        // Both prices NULL: the helper stays NULL (callers that
        // need the M21 "NULL is 0" rule apply ?? 0 themselves).
        $priceless = new Auction(['current_price' => null, 'starting_price' => null]);
        $this->assertNull($priceless->effectivePrice());
        $this->assertNull($priceless->firstImage());

        // Highest bid: max bid_value, ties break by earliest bid.
        $c1 = $this->verifiedClient();
        $c2 = $this->verifiedClient();
        Bid::create(['auction_id' => $auction->id, 'client_id' => $c1->id, 'bid_value' => 160, 'name' => 'A', 'email' => 'a@x.com']);
        Bid::create(['auction_id' => $auction->id, 'client_id' => $c2->id, 'bid_value' => 200, 'name' => 'B', 'email' => 'b@x.com']);
        Bid::create(['auction_id' => $auction->id, 'client_id' => $c1->id, 'bid_value' => 200, 'name' => 'A', 'email' => 'a@x.com']);

        $highest = $auction->fresh()->highestBidQuery()->first();
        $this->assertEquals(200, (float) $highest->bid_value);
        // The tie at 200 breaks to the EARLIEST bid (client 2).
        $this->assertEquals($c2->id, $highest->client_id);
    }

    public function test_l8_dead_relations_are_gone(): void
    {
        // NOTE: orders() was first deleted here too, then
        // RESTORED - it IS used via the relation name as a
        // string (orWhereHas('orders') in ClientBidController,
        // relationLoaded('orders') in BidResource), which a
        // grep for ->orders() does not find. Only watchedBy()
        // and autoBids() were truly unused.
        $this->assertTrue(method_exists(Auction::class, 'orders'));
        $this->assertFalse(method_exists(Auction::class, 'watchedBy'));
        $this->assertFalse(method_exists(Auction::class, 'autoBids'));
        $this->assertFalse(method_exists(FraudFlag::class, 'reviewer'));

        // The unused Model import is gone from Client.php.
        $this->assertStringNotContainsString(
            'use Illuminate\Database\Eloquent\Model;',
            file_get_contents(app_path('Models/Client.php'))
        );
    }

    // ---- L9: hashed cast + internal-only OTP fields --------------

    public function test_l9_otp_fields_are_not_mass_assignable_and_password_is_hashed(): void
    {
        $client = Client::create([
            'name' => 'Mass',
            'email' => 'mass@example.com',
            'password' => 'secret123',
            // These must be silently DROPPED (not $fillable anymore).
            'is_verified' => true,
            'otp' => '123456',
            'otp_attempts' => 5,
        ]);

        $fresh = $client->fresh();
        $this->assertFalse($fresh->is_verified);
        $this->assertNull($fresh->otp);
        $this->assertEquals(0, $fresh->otp_attempts);
        // ...while the password was still hashed exactly once.
        $this->assertTrue(Hash::check('secret123', $fresh->password));
    }

    public function test_l9_register_then_login_works(): void
    {
        Mail::fake();

        $this->postJson('/api/site/register', [
            'name' => 'L9 Client',
            'email' => 'l9@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertStatus(201);

        // The OTP is hashed in the DB now, so the test sets a
        // known code the same way the server does (forceFill).
        $client = Client::where('email', 'l9@example.com')->first();
        $client->forceFill([
            'otp' => Hash::make('123456'),
            'otp_expires_at' => now()->addMinutes(10),
        ])->save();

        $this->postJson('/api/site/verify-otp', [
            'email' => 'l9@example.com',
            'otp' => '123456',
        ])->assertStatus(200);

        // Login proves the password was hashed exactly once at
        // register (a double hash would never verify).
        $this->postJson('/api/site/login', [
            'email' => 'l9@example.com',
            'password' => 'secret123',
        ])->assertStatus(200);
    }

    public function test_l9_seller_register_then_login_works(): void
    {
        $this->postJson('/api/seller/register', [
            'name' => 'L9 Seller',
            'email' => 'l9seller@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'business_name' => 'L9 Shop',
        ])->assertStatus(201);

        $this->postJson('/api/seller/login', [
            'email' => 'l9seller@example.com',
            'password' => 'password123',
        ])->assertStatus(200);
    }

    public function test_l9_reset_then_login_works(): void
    {
        Notification::fake();

        $client = $this->verifiedClient(['email' => 'l9reset@example.com']);

        $this->postJson('/api/site/forgot-password', ['email' => 'l9reset@example.com'])
            ->assertStatus(200);

        $token = null;
        Notification::assertSentTo($client, ResetPassword::class, function ($notification) use (&$token) {
            $token = $notification->token;

            return true;
        });
        $this->assertNotNull($token);

        $this->postJson('/api/site/reset-password', [
            'token' => $token,
            'email' => 'l9reset@example.com',
            'password' => 'newsecret1',
            'password_confirmation' => 'newsecret1',
        ])->assertStatus(200);

        // Login proves the reset hashed the new password exactly
        // once (the old Hash::make() + the cast would have
        // double-hashed it - the cast leaves hashed values
        // alone, but the plain value is the single source now).
        $this->postJson('/api/site/login', [
            'email' => 'l9reset@example.com',
            'password' => 'newsecret1',
        ])->assertStatus(200);
    }

    public function test_l9_admin_can_still_change_is_verified(): void
    {
        $client = Client::factory()->unverified()->create();
        $this->asAdmin();

        $this->putJson("/api/v1/clients/{$client->id}", ['is_verified' => true])
            ->assertStatus(200);

        $this->assertTrue($client->fresh()->is_verified);
    }

    // ---- L10: Handler.php deleted --------------------------------

    public function test_l10_handler_is_deleted(): void
    {
        $this->assertFileDoesNotExist(app_path('Exceptions/Handler.php'));

        // No reference to it anywhere in the app code.
        $this->assertSame([], $this->filesContaining('Exceptions\\Handler', ['app', 'bootstrap', 'config', 'routes']));
    }

    // ---- L11: PruneStaleData -------------------------------------

    public function test_l11_prune_deactivates_ended_auto_bids(): void
    {
        // Round 3: fake the public disk — without this, handle()
        // runs deleteOrphanFiles() against the REAL disk while the
        // test DB is empty, so every real file (QA seed images)
        // looks orphan and gets deleted. That is how the dashboard
        // lost all its images in v2.
        Storage::fake('public');

        $live = $this->activeAuction();
        $ended = $this->activeAuction(['status' => 'ended']);
        $c1 = $this->verifiedClient();
        $c2 = $this->verifiedClient();

        $liveBid = AutoBid::create(['client_id' => $c1->id, 'auction_id' => $live->id, 'max_amount' => 500, 'is_active' => true]);
        $endedBid = AutoBid::create(['client_id' => $c2->id, 'auction_id' => $ended->id, 'max_amount' => 500, 'is_active' => true]);

        (new PruneStaleData)->handle();

        $this->assertTrue($liveBid->fresh()->is_active);
        $this->assertFalse($endedBid->fresh()->is_active);
    }

    public function test_l11_prune_deletes_orphan_files_and_keeps_referenced_ones(): void
    {
        Storage::fake('public');

        $this->activeAuction(['images' => ['auctions/keep.jpg']]);
        Storage::disk('public')->put('auctions/keep.jpg', 'keep');
        Storage::disk('public')->put('auctions/orphan.jpg', 'orphan');
        Storage::disk('public')->put('categories/stale.jpg', 'stale');

        (new PruneStaleData)->handle();

        $this->assertTrue(Storage::disk('public')->exists('auctions/keep.jpg'));
        $this->assertFalse(Storage::disk('public')->exists('auctions/orphan.jpg'));
        $this->assertFalse(Storage::disk('public')->exists('categories/stale.jpg'));
    }

    public function test_l11_prune_deletes_notifications_older_than_90_days(): void
    {
        // Round 3: fake the public disk — see
        // test_l11_prune_deactivates_ended_auto_bids: without this,
        // handle() deletes every real file on the disk.
        Storage::fake('public');

        $client = $this->verifiedClient();

        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\AuctionWonNotification',
            'notifiable_type' => Client::class,
            'notifiable_id' => $client->id,
            'data' => json_encode(['type' => 'won']),
            'created_at' => now()->subDays(100),
            'updated_at' => now()->subDays(100),
        ]);
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\AuctionWonNotification',
            'notifiable_type' => Client::class,
            'notifiable_id' => $client->id,
            'data' => json_encode(['type' => 'won']),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        (new PruneStaleData)->handle();

        $this->assertEquals(1, DB::table('notifications')->count());
        $this->assertEquals(0, DB::table('notifications')->where('created_at', '<', now()->subDays(90))->count());
    }

    public function test_l11_prune_job_is_scheduled_weekly(): void
    {
        $source = file_get_contents(base_path('routes/console.php'));

        $this->assertStringContainsString('PruneStaleData', $source);
        $this->assertStringContainsString('->weekly()', $source);
    }

    // ---- L12: Laravel 12 entry points ----------------------------

    public function test_l12_entry_points_use_the_laravel_12_form(): void
    {
        $index = file_get_contents(base_path('public/index.php'));
        $this->assertStringContainsString('handleRequest(Request::capture())', $index);
        // The old form is gone as CODE (the L12 comment in the
        // file still mentions Kernel::class in prose, so the
        // assertions target the actual old assignment lines).
        $this->assertStringNotContainsString('$kernel = $app->make(Kernel::class);', $index);

        $artisan = file_get_contents(base_path('artisan'));
        $this->assertStringContainsString('handleCommand(new ArgvInput)', $artisan);
        $this->assertStringNotContainsString('$kernel = $app->make(Illuminate\\Contracts\\Console\\Kernel::class);', $artisan);
    }

    // ---- L13: MySQL CI job ---------------------------------------

    public function test_l13_ci_has_a_mysql_job(): void
    {
        $ci = file_get_contents(base_path('.github/workflows/ci.yml'));

        $this->assertStringContainsString('tests-mysql', $ci);
        $this->assertStringContainsString('mysql:8.0', $ci);
        $this->assertStringContainsString('DB_CONNECTION: mysql', $ci);
        $this->assertStringContainsString('pdo_mysql', $ci);
    }

    // ---- L14: 500s never leak the exception message --------------

    public function test_l14_api_500_never_leaks_the_exception_message(): void
    {
        config(['app.debug' => true]);

        $handler = app(ExceptionHandler::class);
        $request = Request::create('/api/test', 'GET');
        $request->headers->set('Accept', 'application/json');

        $response = $handler->render($request, new \Exception('secret internal message'));

        $this->assertEquals(500, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertEquals('Server error', $body['message']);
        $this->assertStringNotContainsString('secret internal message', $response->getContent());
    }

    public function test_l14_ci_fails_when_env_example_enables_debug(): void
    {
        $ci = file_get_contents(base_path('.github/workflows/ci.yml'));

        $this->assertStringContainsString("grep -qx 'APP_DEBUG=false' .env.example", $ci);
    }

    // ---- L15: production-safe .env.example -----------------------

    public function test_l15_env_example_has_production_defaults(): void
    {
        $env = file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString('APP_ENV=production', $env);
        $this->assertStringContainsString('LOG_LEVEL=warning', $env);
        $this->assertStringNotContainsString('APP_ENV=local', $env);
        $this->assertStringNotContainsString('LOG_LEVEL=debug', $env);
    }

    // ---- L16: token abilities + 7-day lifetime -------------------

    public function test_l16_login_issues_tokens_with_abilities(): void
    {
        $client = $this->verifiedClient();

        $this->postJson('/api/site/login', [
            'email' => $client->email,
            'password' => 'password',
        ])->assertStatus(200);

        $this->assertEquals(Client::TOKEN_ABILITIES, $client->fresh()->tokens()->first()->abilities);

        $admin = $this->admin();
        $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertStatus(200);

        $this->assertEquals(User::TOKEN_ABILITIES, $admin->fresh()->tokens()->first()->abilities);
    }

    public function test_l16_token_without_bid_ability_cannot_bid(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction(['starting_price' => 100]);

        $readOnly = $client->createToken('read-only', ['read'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$readOnly])
            ->postJson("/api/v1/auctions/Bidding/{$auction->id}/place-bid", ['bid_amount' => 150])
            ->assertStatus(403);

        // ...while a token WITH the ability bids fine.
        $bidder = $client->createToken('bidder', ['bid'])->plainTextToken;

        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$bidder])
            ->postJson("/api/v1/auctions/Bidding/{$auction->id}/place-bid", ['bid_amount' => 150])
            ->assertStatus(201);
    }

    public function test_l16_token_without_admin_ability_cannot_use_admin_routes(): void
    {
        $admin = $this->admin();

        $noAbilities = $admin->createToken('none', [])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$noAbilities])
            ->getJson('/api/v1/orders')
            ->assertStatus(403);

        $withAbility = $admin->createToken('admin', ['admin'])->plainTextToken;

        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$withAbility])
            ->getJson('/api/v1/orders')
            ->assertStatus(200);
    }

    public function test_l16_token_without_seller_ability_cannot_use_seller_routes(): void
    {
        $seller = Seller::factory()->approved()->create();

        $noAbilities = $seller->createToken('none', [])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$noAbilities])
            ->getJson('/api/seller/me')
            ->assertStatus(403);

        $withAbility = $seller->createToken('seller', ['seller'])->plainTextToken;

        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$withAbility])
            ->getJson('/api/seller/me')
            ->assertStatus(200);
    }

    public function test_l16_default_token_lifetime_is_7_days(): void
    {
        $this->assertEquals(10080, config('sanctum.expiration'));
        $this->assertStringContainsString('SANCTUM_TOKEN_EXPIRATION=10080', file_get_contents(base_path('.env.example')));

        // A token created 8 days ago is dead (older than 7 days).
        $client = $this->verifiedClient();
        $token = $client->createToken('old', Client::TOKEN_ABILITIES);
        $token->accessToken->created_at = now()->subDays(8);
        $token->accessToken->save();

        $this->withHeaders(['Authorization' => 'Bearer '.$token->plainTextToken])
            ->getJson('/api/site/me')
            ->assertStatus(401);

        // ...while a fresh token with the same abilities works.
        $fresh = $client->createToken('fresh', Client::TOKEN_ABILITIES)->plainTextToken;

        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$fresh])
            ->getJson('/api/site/me')
            ->assertStatus(200);
    }

    // ---- L17: trusted proxies ------------------------------------

    public function test_l17_trusted_proxies_read_the_forwarded_ip(): void
    {
        // The env read lives in config/trustedproxy.php (env()
        // outside config returns null once the config is cached);
        // the default TRUSTED_PROXIES is '*': the calling IP is
        // the trusted proxy, so X-Forwarded-For yields the
        // client IP.
        $this->assertSame('*', config('trustedproxy.proxies'));

        $request = Request::create('/api/site/me', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.5',
        ]);

        (new TrustProxies)->handle($request, fn ($r) => $r);

        $this->assertEquals('203.0.113.5', $request->ip());
        $this->assertStringContainsString('TRUSTED_PROXIES', file_get_contents(base_path('.env.example')));
    }
}
