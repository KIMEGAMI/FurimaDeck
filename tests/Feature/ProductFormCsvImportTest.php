<?php

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\Marketplace;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\FurimaDeckSalesAnalysisService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProductFormCsvImportTest extends TestCase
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
            'email_verified_at' => now(), 'subscription_plan' => User::SUBSCRIPTION_ACTIVE, 'subscription_status' => 'active',
        ]);
    }

    private function preview(User $user, string $csv): TestResponse
    {
        return $this->actingAs($user)->post(route('products.imports.preview'), [
            'csv_format' => 'form', 'csv_file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ]);
    }

    public function test_form_csv_previews_commits_and_displays_stock_and_sold_products(): void
    {
        $user = $this->owner();
        $root = ProductCategory::create(['name' => '衣類', 'slug' => 'clothes', 'is_active' => true]);
        $child = ProductCategory::create(['parent_id' => $root->id, 'name' => 'メンズ', 'slug' => 'mens', 'is_active' => true]);
        $leaf = ProductCategory::create(['parent_id' => $child->id, 'name' => 'ジャケット', 'slug' => 'jacket', 'is_active' => true]);
        $market = Marketplace::create(['code' => 'mercari', 'name' => 'メルカリ', 'base_url' => 'https://example.test',
            'fee_type' => 'percentage', 'default_fee_rate' => 10, 'is_active' => true]);
        $csv = "internal_sku,product_name,category_path,purchase_unit_cost,marketplace_code,listing_price,sale_state,sold_price,sold_at,shipping_fee\n"
            ."FORM-STOCK,在庫商品,衣類 > メンズ > ジャケット,1000,mercari,3000,stock,,,\n"
            ."FORM-SOLD,売却商品,衣類 > メンズ > ジャケット,1000,mercari,,sold,3000,2026-11-01,200\n";
        $this->preview($user, $csv);
        $batch = ImportBatch::where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->assertSame(0, $batch->failed_rows);
        $this->actingAs($user)->get(route('products.imports.show', $batch))->assertOk()->assertSee('売却商品');
        $this->post(route('products.imports.commit', $batch))->assertRedirect(route('products.index'))->assertSessionHasNoErrors();
        $stock = $user->products()->where('internal_sku', 'FORM-STOCK')->firstOrFail();
        $sold = $user->products()->where('internal_sku', 'FORM-SOLD')->firstOrFail();
        $this->assertSame($leaf->id, $stock->category_id);
        $this->assertSame(1, $stock->quantity_available);
        $this->assertSame('active', $stock->listings()->firstOrFail()->status);
        $this->assertSame(0, $sold->quantity_available);
        $sale = $sold->sales()->firstOrFail();
        $this->assertSame($market->id, $sale->marketplace_id);
        $this->assertSame(1, $sale->quantity);
        $this->assertSame(300, $sale->sales_fee);
        $this->assertSame(1500, $sale->net_profit);
        $this->actingAs($user)->get(route('products.edit', $sold))->assertOk()->assertSee('売却商品');
    }

    public function test_form_rejects_legacy_quantity_and_unknown_columns(): void
    {
        $user = $this->owner();
        $this->preview($user, "internal_sku,product_name,purchase_quantity\nBAD,商品,2\n")->assertSessionHasErrors('csv_file');
        $this->assertSame(0, $user->products()->count());
    }

    public function test_csv_help_exposes_only_current_columns_and_no_legacy_downloads(): void
    {
        $this->actingAs($this->owner())->get(route('products.imports.create'))->assertOk()
            ->assertSee('CSVヘッダの説明を開く')
            ->assertSee('category_path')
            ->assertSee('shipping_fee')
            ->assertDontSee('purchase_quantity')
            ->assertDontSee('quantity_available')
            ->assertDontSee('旧形式CSV')
            ->assertDontSee('旧商品CSV')
            ->assertDontSee(route('furimadeck-export.products-backup'), false);
    }

    public function test_duplicate_existing_product_aborts_the_entire_form_import(): void
    {
        $owner = $this->owner();
        $existing = $owner->products()->create(['internal_sku' => 'EXISTING', 'product_name' => '元の商品',
            'condition' => 'used', 'purchase_unit_cost' => 500, 'purchase_quantity' => 1, 'quantity_available' => 1]);
        $this->preview($owner, "internal_sku,product_name\nNEW,新規\nEXISTING,上書き不可\n")->assertRedirect();
        $batch = ImportBatch::where('user_id', $owner->id)->latest('id')->firstOrFail();
        $this->actingAs($owner)->post(route('products.imports.commit', $batch))->assertSessionHasErrors('csv_file');
        $this->assertSame('元の商品', $existing->fresh()->product_name);
        $this->assertSame(1, $owner->products()->count());
    }

    public function test_ambiguous_category_and_other_users_supplier_are_not_committed(): void
    {
        $user = $this->owner();
        $other = $this->owner();
        $supplier = $other->suppliers()->create(['name' => '他人の仕入先', 'type' => 'other']);
        ProductCategory::create(['name' => '衣類', 'slug' => 'clothes-one', 'is_active' => true]);
        ProductCategory::create(['name' => '衣類', 'slug' => 'clothes-two', 'is_active' => true]);
        $this->preview($user, "internal_sku,product_name,category_path,supplier_id\nBAD,商品,衣類,{$supplier->id}\n");
        $batch = ImportBatch::where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->assertSame(1, $batch->failed_rows);
        $this->actingAs($user)->post(route('products.imports.commit', $batch))->assertUnprocessable();
        $this->assertSame(0, $user->products()->count());
    }

    public function test_fifty_current_form_rows_import_without_changing_existing_or_other_users_data(): void
    {
        $owner = $this->owner();
        $other = $this->owner();
        $existing = $owner->products()->create(['internal_sku' => 'EXISTING', 'product_name' => '既存商品',
            'condition' => 'used', 'purchase_unit_cost' => 500, 'purchase_quantity' => 1, 'quantity_available' => 1]);
        $otherProduct = $other->products()->create(['internal_sku' => 'OTHER', 'product_name' => '別ユーザーの商品',
            'condition' => 'used', 'purchase_unit_cost' => 800, 'purchase_quantity' => 1, 'quantity_available' => 1]);
        $supplier = $owner->suppliers()->create(['name' => '仕入先', 'type' => 'store']);
        $root = ProductCategory::create(['name' => '衣類', 'slug' => 'root', 'is_active' => true]);
        $leaf = ProductCategory::create(['parent_id' => $root->id, 'name' => '上着', 'slug' => 'outer', 'is_active' => true]);
        Marketplace::create(['code' => 'mercari', 'name' => 'メルカリ', 'base_url' => 'https://example.test',
            'fee_type' => 'percentage', 'default_fee_rate' => 10, 'is_active' => true]);
        $lines = ['internal_sku,product_name,condition,category_path,purchase_date,purchase_unit_cost,purchase_shipping_cost,supplier_id,marketplace_code,listed_at,listing_price,sale_state,sold_price,sold_at,shipping_fee'];
        foreach (range(1, 50) as $number) {
            $sold = $number % 2 === 0;
            $listed = $number % 4 < 2;
            $lines[] = implode(',', [
                'FORM-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT), '合成商品'.$number, 'used', '衣類 > 上着',
                '2026-10-01', '1000', '0', $supplier->id,
                $listed || $sold ? 'mercari' : '', $listed ? '2026-10-02' : '', $listed ? '3500' : '',
                $sold ? 'sold' : 'stock', $sold ? '3000' : '', $sold ? '2026-11-01' : '', $sold ? '200' : '',
            ]);
        }
        $this->preview($owner, implode("\n", $lines));
        $batch = ImportBatch::where('user_id', $owner->id)->latest('id')->firstOrFail();
        $this->assertSame(50, $batch->success_rows);
        $this->assertSame(0, $batch->failed_rows);
        $this->actingAs($owner)->get(route('products.imports.show', $batch))->assertOk()->assertSee('全50行');
        $this->post(route('products.imports.commit', $batch))->assertRedirect(route('products.index'))->assertSessionHasNoErrors();
        $this->assertSame(50, $owner->products()->where('internal_sku', 'like', 'FORM-%')->count());
        $this->assertSame(50, $owner->products()->where('category_id', $leaf->id)->where('supplier_id', $supplier->id)->count());
        $this->assertSame(25, $owner->sales()->count());
        $this->assertSame(25, $owner->listings()->count());
        $this->assertSame(25, $owner->products()->where('quantity_available', 0)->count());
        $summary = app(FurimaDeckSalesAnalysisService::class)->report($owner, CarbonImmutable::parse('2026-11-01'))['summary'];
        $this->assertSame(75000, $summary['sales_total']);
        $this->assertSame(37500, $summary['profit_total']);
        config(['furimadeck.inventory.product_list_per_page' => 100]);
        $response = $this->actingAs($owner)->get(route('products.index'))->assertOk();
        foreach (range(1, 50) as $number) {
            $response->assertSee('合成商品'.$number);
        }
        $response->assertDontSee('別ユーザーの商品');
        $this->assertSame('既存商品', $existing->fresh()->product_name);
        $this->assertSame(1, $existing->fresh()->quantity_available);
        $this->assertSame('別ユーザーの商品', $otherProduct->fresh()->product_name);
        $this->assertSame(1, $other->products()->count());
    }
}
