<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Category;
use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * QA mandate (2026-11-30) — fixes from the pre-handover sweep.
 *
 * F1 - Product creation without an image returned 500: the request
 * allowed 'image' => 'nullable' and the dashboard form treats the
 * image as optional, but the column was NOT NULL (original
 * migration). Migration 000032 makes it nullable; the resource
 * already returns null for a missing image.
 *
 * M2 - Admin cancel on an overdue order succeeded (200) while
 * mark-paid correctly refused with 409 (M4 guard). Cancel now
 * carries the same deadline guard, so an overdue order belongs
 * to the expiry job (runner-up offer) instead of being cancelled
 * past the runner-up.
 *
 * L1 - Auction creation returned status/anti_sniping_enabled/
 * extend_minutes as null: the freshly created model does not
 * carry the DB defaults. The controller refreshes the model
 * before responding now.
 */
class QaMandateFixesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function asAdmin(User $user): void
    {
        Sanctum::actingAs($user, ['*'], 'api');
    }

    /** F1: creating a product without an image succeeds with a null image. */
    public function test_product_create_without_image_returns_201_with_null_image(): void
    {
        $this->asAdmin($this->admin());

        $response = $this->postJson('/api/v1/products/create', [
            'name' => 'QA No Image Product',
            'description' => 'Created without an image.',
            'price' => 10,
            'stock' => 5,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.image', null);
        $this->assertDatabaseHas('products', ['name' => 'QA No Image Product', 'image' => null]);
    }

    /** F1: creating a product WITH an image still works. */
    public function test_product_create_with_image_returns_201(): void
    {
        Storage::fake('public');
        $this->asAdmin($this->admin());

        $response = $this->postJson('/api/v1/products/create', [
            'name' => 'QA With Image Product',
            'description' => 'Created with an image.',
            'price' => 20,
            'stock' => 3,
            'image' => UploadedFile::fake()->image('p.jpg'),
        ]);

        $response->assertStatus(201);
        $response->assertJsonStructure(['data' => ['id', 'name', 'image']]);
        $this->assertNotNull($response->json('data.image'));
        $this->assertDatabaseHas('products', ['name' => 'QA With Image Product']);
    }

    /** M2: cancelling an order past its payment deadline is refused (409). */
    public function test_admin_cancel_overdue_order_returns_409(): void
    {
        $admin = $this->admin();
        $this->asAdmin($admin);

        $auction = Auction::factory()->create(['status' => 'awaiting_payment']);
        $client = Client::factory()->create(['is_verified' => true]);
        $order = Order::create([
            'auction_id' => $auction->id,
            'client_id' => $client->id,
            'amount' => 1000,
            'status' => 'pending_payment',
            'payment_deadline' => now()->subDay(),
        ]);

        $response = $this->postJson("/api/v1/orders/{$order->id}/cancel");

        $response->assertStatus(409);
        $response->assertJsonPath('message', 'This order has passed its payment deadline and can no longer be cancelled. It will be expired by the payment-expiry process.');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending_payment']);
        $this->assertDatabaseHas('auctions', ['id' => $auction->id, 'status' => 'awaiting_payment']);
    }

    /** M2: cancelling an order still inside its deadline works (200). */
    public function test_admin_cancel_in_time_order_returns_200(): void
    {
        $admin = $this->admin();
        $this->asAdmin($admin);

        $auction = Auction::factory()->create(['status' => 'awaiting_payment']);
        $client = Client::factory()->create(['is_verified' => true]);
        $order = Order::create([
            'auction_id' => $auction->id,
            'client_id' => $client->id,
            'amount' => 1000,
            'status' => 'pending_payment',
            'payment_deadline' => now()->addDay(),
        ]);

        $response = $this->postJson("/api/v1/orders/{$order->id}/cancel");

        $response->assertStatus(200);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('auctions', ['id' => $auction->id, 'status' => 'ended']);
    }

    /** L1: auction creation returns the stored defaults, not nulls. */
    public function test_auction_create_response_carries_db_defaults(): void
    {
        Storage::fake('public');
        $this->asAdmin($this->admin());
        $category = Category::factory()->create();

        $response = $this->postJson('/api/v1/auctions/create', [
            'title' => 'QA Defaults Auction',
            'description' => 'Checks the create response.',
            'starting_price' => 100,
            'category_id' => $category->id,
            'start_time' => now()->addHour()->toDateTimeString(),
            'end_time' => now()->addDays(2)->toDateTimeString(),
            'images' => [UploadedFile::fake()->image('a.jpg')],
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.status', 'active');
        $response->assertJsonPath('data.current_price', null);
        $this->assertNotNull($response->json('data.anti_sniping_enabled'));
        $this->assertNotNull($response->json('data.extend_minutes'));
    }
}
