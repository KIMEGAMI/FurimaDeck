<?php

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\Marketplace;
use App\Models\User;
use App\Services\FurimaDeckExternalSalesImportService;
use App\Services\FurimaDeckRestoreCsvService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class FurimaDeckBetaImportLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config([
            'database.connections.furimadeck' => $connection,
            'furimadeck.cutover_enabled' => true,
            'furimadeck.product_management_enabled' => true,
            'furimadeck_beta.free_beta_enabled' => true,
        ]);
        DB::purge('furimadeck');
        DB::setDefaultConnection('furimadeck');
        $this->artisan('migrate', [
            '--database' => 'furimadeck',
            '--path' => 'database/migrations/furimadeck',
        ])->assertSuccessful();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('sqlite');
        DB::purge('furimadeck');

        parent::tearDown();
    }

    public function test_product_csv_rejects_an_over_limit_batch_without_partial_writes(): void
    {
        $user = $this->userWithProducts(99);
        $batch = $this->previewProducts($user, ['NEW-1', 'NEW-2']);

        $this->actingAs($user)->post(route('products.imports.commit', $batch))
            ->assertRedirect()->assertSessionHasErrors('csv_file');
        $this->assertSame(99, $user->products()->count());
        $this->assertSame('preview', $batch->fresh()->status);

        $batch = $this->previewProducts($user, ['NEW-1']);
        $this->post(route('products.imports.commit', $batch))->assertRedirect(route('products.index'));
        $this->assertSame(100, $user->products()->count());

        $batch = $this->previewProducts($user, ['NEW-2']);
        $this->post(route('products.imports.commit', $batch))->assertSessionHasErrors('csv_file');
        $this->assertSame(100, $user->products()->count());
    }

    public function test_restore_and_external_import_roll_back_when_the_second_product_exceeds_the_limit(): void
    {
        $user = $this->userWithProducts(99);
        Marketplace::query()->create([
            'code' => 'yahoo_auctions', 'name' => 'ヤフオク', 'base_url' => 'https://auctions.yahoo.co.jp/',
            'fee_type' => 'percentage', 'default_fee_rate' => 10, 'is_active' => true,
        ]);

        foreach (['restore', 'external'] as $kind) {
            try {
                DB::transaction(function () use ($user, $kind): void {
                    foreach (['NEW-1', 'NEW-2'] as $sku) {
                        if ($kind === 'restore') {
                            app(FurimaDeckRestoreCsvService::class)->commit($user, [
                                'management_id' => $sku, 'title' => '商品', 'comment' => '',
                                'platform' => 'yahoo_auctions', 'parent_category' => '', 'category' => '',
                                'purchase_price' => '1000', 'sold_price' => '2000',
                                'sales_fee_rate' => '10', 'shipping_fee' => '100',
                                'status' => 'sold', 'sold_at' => '2026-09-01',
                            ]);
                        } else {
                            app(FurimaDeckExternalSalesImportService::class)->commitParsed($user, [
                                'management_id' => $sku, 'title' => '商品', 'quantity' => 1,
                                'sold_at' => '2026-09-01', 'sold_price' => 2000,
                                'sales_fee' => 200, 'shipping_fee' => 100,
                            ], 'yahoo_auctions');
                        }
                    }
                });
                $this->fail('上限超過が拒否されませんでした。');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('商品登録上限', $exception->getMessage());
            }

            $this->assertSame(99, $user->products()->count());
            $this->assertSame(0, $user->listings()->count());
            $this->assertSame(0, $user->sales()->count());
        }
    }

    public function test_beta_blocks_direct_import_and_billing_for_unsubscribed_users(): void
    {
        $user = $this->userWithProducts(0);
        $this->actingAs($user)->post(route('furimadeck-sales.import.yahoo-auctions'))->assertNotFound();
        $this->post(route('furimadeck-sales.import.mercari-shops'))->assertNotFound();
        $this->get(route('furimadeck-accounting.index'))->assertNotFound();
        $this->get(route('furimadeck-billing.index'))->assertNotFound();
        $this->post(route('furimadeck-billing.portal'))->assertNotFound();
    }

    private function userWithProducts(int $count): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        for ($index = 1; $index <= $count; $index++) {
            $user->products()->create([
                'internal_sku' => 'EXISTING-'.$index, 'product_name' => '商品 '.$index,
                'condition' => 'used', 'purchase_unit_cost' => 1000,
                'purchase_quantity' => 1, 'quantity_available' => 1, 'inventory_status' => 'in_stock',
            ]);
        }

        return $user;
    }

    /** @param list<string> $skus */
    private function previewProducts(User $user, array $skus): ImportBatch
    {
        $csv = "product_id,product_name,condition,purchase_unit_cost,purchase_quantity,quantity_available,inventory_status\n";
        foreach ($skus as $sku) {
            $csv .= $sku.",商品,used,1000,1,1,in_stock\n";
        }
        $this->actingAs($user)->post(route('products.imports.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ])->assertSessionHasNoErrors();

        return ImportBatch::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }
}
