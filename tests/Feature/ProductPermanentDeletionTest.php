<?php

namespace Tests\Feature;

use App\Models\Marketplace;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductPermanentDeletionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config([
            'database.connections.furimadeck' => $connection,
            'furimadeck.cutover_enabled' => true,
            'furimadeck.product_management_enabled' => true,
            'furimadeck.product_images.disk' => 'local',
            'furimadeck.product_images.allowed_disks' => ['local'],
        ]);
        DB::purge('furimadeck');
        DB::setDefaultConnection('furimadeck');
        $this->artisan('migrate', ['--database' => 'furimadeck', '--path' => 'database/migrations/furimadeck'])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('sqlite');
        DB::purge('furimadeck');
        parent::tearDown();
    }

    private function owner(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'subscription_plan' => User::SUBSCRIPTION_ACTIVE,
            'subscription_status' => 'active',
        ]);
    }

    private function createProduct(User $owner, string $sku): Product
    {
        $this->actingAs($owner)->post(route('products.store'), [
            'internal_sku' => $sku, 'product_name' => '削除テスト '.$sku,
            'condition' => 'used', 'purchase_unit_cost' => 1000,
        ])->assertSessionHasNoErrors()->assertRedirect(route('products.index'));

        return $owner->products()->where('internal_sku', $sku)->firstOrFail();
    }

    public function test_sold_product_requires_explicit_confirmation_and_only_removes_its_own_records(): void
    {
        $owner = $this->owner();
        $other = $this->owner();
        $product = $this->createProduct($owner, 'DELETE-A');
        $otherProduct = $this->createProduct($other, 'DELETE-B');
        $market = Marketplace::create([
            'code' => 'delete-test', 'name' => 'テスト', 'base_url' => 'https://example.test',
            'fee_type' => 'percentage', 'default_fee_rate' => 0, 'is_active' => true,
        ]);
        $this->actingAs($owner)->post(route('listings.store'), [
            'product_id' => $product->id, 'marketplace_id' => $market->id,
            'listing_title' => '削除テスト', 'listing_price' => 3000, 'expected_fee_rate' => 0,
            'status' => 'active', 'sender_region' => '東京都', 'shipping_method' => '通常配送',
        ])->assertSessionHasNoErrors();
        $listing = $product->listings()->firstOrFail();
        $this->actingAs($owner)->post(route('furimadeck-sales.store'), [
            'product_id' => $product->id, 'marketplace_id' => $market->id,
            'listing_id' => $listing->id, 'quantity' => 1, 'cost_basis' => 1000,
            'sold_price' => 3000, 'sold_at' => now()->toDateString(), 'shipping_fee' => 0,
        ])->assertSessionHasNoErrors();
        $sale = $product->sales()->firstOrFail();
        $disk = Storage::fake('local');
        $path = 'products/'.$owner->id.'/delete-test.webp';
        $disk->put($path, 'synthetic');
        $product->images()->create(['original_path' => $path, 'storage_disk' => 'local', 'mime_type' => 'image/webp', 'file_size' => 9]);

        $this->actingAs($owner)->get(route('products.edit', $product))->assertOk()
            ->assertSee('販売履歴も削除され')->assertSee('外部フリマサイトの掲載は残る');
        $this->delete(route('products.destroy', $product), ['confirm_deletion' => '1'])
            ->assertSessionHasErrors('confirm_deletion');
        $this->actingAs($other)->delete(route('products.destroy', $product), [
            'confirm_deletion' => '1', 'confirm_sales_deletion' => '1',
        ])->assertNotFound();
        $this->assertDatabaseHas('sales', ['id' => $sale->id], 'furimadeck');
        $this->actingAs($owner)->delete(route('products.destroy', $product), [
            'confirm_deletion' => '1', 'confirm_sales_deletion' => '1',
        ])->assertRedirect(route('products.index'))->assertSessionHas('success');

        $this->assertDatabaseMissing('products', ['id' => $product->id], 'furimadeck');
        $this->assertDatabaseMissing('sales', ['id' => $sale->id], 'furimadeck');
        $this->assertDatabaseMissing('listings', ['id' => $listing->id], 'furimadeck');
        $this->assertDatabaseMissing('product_inventory_events', ['product_id' => $product->id], 'furimadeck');
        $this->assertDatabaseHas('products', ['id' => $otherProduct->id], 'furimadeck');
        $this->assertSame(0, (int) DB::connection('furimadeck')->table('sales')->where('user_id', $owner->id)->sum('sold_price'));
        $disk->assertMissing($path);
        $this->assertNotNull(
            DB::connection('furimadeck')->table('product_image_deletion_outbox')->where('object_key', $path)->value('completed_at')
        );
        $this->actingAs($owner)->delete(route('products.destroy', $product), [
            'confirm_deletion' => '1', 'confirm_sales_deletion' => '1',
        ])->assertNotFound();
    }

    public function test_unsold_product_can_be_deleted_without_sales_confirmation(): void
    {
        $owner = $this->owner();
        $product = $this->createProduct($owner, 'DELETE-UNSOLD');
        $this->actingAs($owner)->delete(route('products.destroy', $product), ['confirm_deletion' => '1'])
            ->assertRedirect(route('products.index'))->assertSessionHas('success');
        $this->assertDatabaseMissing('products', ['id' => $product->id], 'furimadeck');
    }

    public function test_invalid_image_key_preserves_product_and_outbox(): void
    {
        $owner = $this->owner();
        $product = $this->createProduct($owner, 'DELETE-UNSAFE');
        $product->images()->create(['original_path' => 'products/another-user/image.webp',
            'storage_disk' => 'local', 'mime_type' => 'image/webp', 'file_size' => 9]);
        $this->actingAs($owner)->delete(route('products.destroy', $product), ['confirm_deletion' => '1'])
            ->assertSessionHasErrors('confirm_deletion');
        $this->assertDatabaseHas('products', ['id' => $product->id], 'furimadeck');
        $this->assertDatabaseCount('product_image_deletion_outbox', 0, 'furimadeck');
    }

    public function test_sale_accounting_original_is_preserved(): void
    {
        $owner = $this->owner();
        $product = $this->createProduct($owner, 'DELETE-SALE-ACCOUNTING');
        $market = Marketplace::create(['code' => 'accounting-test', 'name' => 'テスト',
            'base_url' => 'https://example.test', 'fee_type' => 'percentage', 'default_fee_rate' => 0, 'is_active' => true]);
        $sale = $owner->sales()->create(['product_id' => $product->id, 'marketplace_id' => $market->id,
            'internal_sku_snapshot' => $product->internal_sku, 'product_name_snapshot' => $product->product_name,
            'quantity' => 1, 'sold_price' => 3000, 'sold_at' => now(), 'status' => 'completed', 'net_profit' => 2000]);
        $entry = $owner->accountingEntries()->create(['sale_id' => $sale->id,
            'transaction_date' => now()->toDateString(), 'management_id' => 'TEST-SALE', 'title' => '販売原本']);
        $this->actingAs($owner)->delete(route('products.destroy', $product), [
            'confirm_deletion' => '1', 'confirm_sales_deletion' => '1',
        ])->assertSessionHasErrors('confirm_deletion');
        $this->assertDatabaseHas('sales', ['id' => $sale->id], 'furimadeck');
        $this->assertDatabaseHas('accounting_entries', ['id' => $entry->id], 'furimadeck');
    }
}
