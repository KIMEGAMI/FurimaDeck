<?php

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\User;
use App\Services\FurimaDeckEntitlements;
use App\Services\ProductCsvSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FurimaDeckReleaseBetaCapacityTest extends TestCase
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
            'furimadeck_beta.free_beta_enabled' => true,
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

    private function owner(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['email_verified_at' => now()], $attributes));
    }

    private function seedProducts(User $owner, int $count): void
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'user_id' => $owner->id, 'internal_sku' => 'EXISTING-'.$i,
                'product_name' => '既存商品'.$i, 'condition' => 'used',
                'purchase_unit_cost' => 100, 'purchase_quantity' => 1,
                'quantity_available' => $i % 2,
                'inventory_status' => $i % 2 ? 'in_stock' : 'out_of_stock',
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        if ($rows !== []) {
            DB::table('products')->insert($rows);
        }
    }

    public function test_beta_limits_free_paid_admin_and_demo_accounts(): void
    {
        $users = [
            $this->owner(),
            $this->owner(['subscription_plan' => User::SUBSCRIPTION_ACTIVE, 'subscription_status' => 'active']),
            $this->owner(['is_admin' => true]),
            $this->owner(),
        ];
        config(['demo.user_enabled' => true, 'demo.user_email' => $users[3]->email]);
        foreach ($users as $owner) {
            $this->assertSame(100, app(FurimaDeckEntitlements::class)->productLimit($owner));
            $this->seedProducts($owner, 100);
            $this->actingAs($owner)->post(route('products.store'), [
                'internal_sku' => 'EXTRA', 'product_name' => '追加',
                'condition' => 'used', 'purchase_unit_cost' => 100,
            ])->assertSessionHasErrors('product_limit');
            $this->assertSame(100, $owner->products()->count());
        }
    }

    public function test_csv_rechecks_capacity_after_preview_without_partial_writes(): void
    {
        $owner = $this->owner();
        $other = $this->owner();
        $this->seedProducts($owner, 99);
        $this->seedProducts($other, 100);
        $csv = "internal_sku,product_name,category_path,sale_state\nNEW,追加, ,stock\n";
        $this->actingAs($owner)->post(route('products.imports.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ])->assertSessionHasNoErrors();
        $batch = ImportBatch::where('user_id', $owner->id)->latest('id')->firstOrFail();
        $this->post(route('products.imports.commit', $batch))->assertSessionHasNoErrors();
        $this->assertSame(100, $owner->products()->count());
        $this->assertSame(100, $other->products()->count());
        $this->post(route('products.store'), [
            'internal_sku' => 'EXTRA', 'product_name' => '追加',
            'condition' => 'used', 'purchase_unit_cost' => 100,
        ])->assertSessionHasErrors('product_limit');
    }

    public function test_beta_off_preserves_plan_limits(): void
    {
        config(['furimadeck_beta.free_beta_enabled' => false]);
        $entitlements = app(FurimaDeckEntitlements::class);
        $this->assertSame((int) config('furimadeck.plans.free.product_limit'), $entitlements->productLimit($this->owner()));
        $this->assertNull($entitlements->productLimit($this->owner([
            'subscription_plan' => User::SUBSCRIPTION_ACTIVE, 'subscription_status' => 'active',
        ])));
    }

    public function test_current_sixteen_column_csv_at_limit(): void
    {
        $owner = $this->owner();
        $headers = ProductCsvSchema::FORM_HEADERS;
        $this->assertCount(16, $headers);
        $handle = fopen('php://memory', 'w+');
        fputcsv($handle, $headers);
        for ($i = 1; $i <= 100; $i++) {
            $row = array_fill_keys($headers, '');
            $row['internal_sku'] = 'CSV-'.$i;
            $row['product_name'] = '商品'.$i;
            $row['condition'] = 'used';
            $row['purchase_unit_cost'] = '100';
            $row['sale_state'] = 'stock';
            fputcsv($handle, array_values($row));
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        $this->actingAs($owner)->post(route('products.imports.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ])->assertSessionHasNoErrors();
        $batch = ImportBatch::where('user_id', $owner->id)->latest('id')->firstOrFail();
        $this->assertSame(100, $batch->success_rows);
        $this->post(route('products.imports.commit', $batch))->assertSessionHasNoErrors();
        $this->assertSame(100, $owner->products()->count());
        $this->post(route('products.imports.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('products.csv', "internal_sku,product_name,category_path,sale_state\nEXTRA,追加,,stock\n"),
        ])->assertSessionHasNoErrors();
        $extra = ImportBatch::where('user_id', $owner->id)->latest('id')->firstOrFail();
        $this->get(route('products.imports.show', $extra))->assertSee('商品登録上限を超えています');
        $this->post(route('products.imports.commit', $extra))->assertSessionHasErrors('csv_file');
        $this->assertSame(100, $owner->products()->count());
    }
}
