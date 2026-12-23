<?php

namespace Tests\Feature;

use App\Models\Marketplace;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FurimaDeckDashboardTest extends TestCase
{
    private const SALE_PRICE = 12000;

    private const SALE_PROFIT = 4200;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config()->set('database.connections.furimadeck', $connection);
        config()->set('furimadeck.cutover_enabled', true);
        config()->set('furimadeck.product_management_enabled', true);
        DB::purge('furimadeck');
        DB::setDefaultConnection('furimadeck');

        $this->artisan('migrate', [
            '--database' => 'furimadeck',
            '--path' => 'database/migrations/furimadeck',
        ])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('sqlite');
        DB::purge('furimadeck');

        parent::tearDown();
    }

    public function test_free_beta_navigation_hides_billing_and_accounting_for_free_users(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->get(route('furimadeck-dashboard'))
            ->assertOk()
            ->assertSee(route('suppliers.index'), false)
            ->assertSee(route('listings.index'), false)
            ->assertSee('設定・サポート')
            ->assertSee(route('products.imports.create'), false)
            ->assertSee(route('furimadeck-sales.index'), false)
            ->assertSee(route('furimadeck-analytics.advanced'), false)
            ->assertDontSee(route('furimadeck-billing.index'), false)
            ->assertDontSee(route('furimadeck-accounting.index'), false);

        $this->actingAs($user)->get(route('furimadeck-account.edit'))
            ->assertOk()
            ->assertDontSee(route('furimadeck-billing.index'), false);
    }

    public function test_free_beta_allows_business_features_without_a_subscription(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user);
        foreach ([
            'furimadeck-sales.index',
            'products.imports.create',
            'furimadeck-analytics.advanced',
            'furimadeck-improvement.index',
        ] as $route) {
            $this->get(route($route))->assertOk();
        }

        $this->get(route('furimadeck-accounting.index'))->assertNotFound();
        $this->post(route('furimadeck-billing.checkout'))->assertRedirect()->assertSessionHas('error');
    }

    public function test_free_beta_preserves_billing_access_for_existing_subscribers(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'subscription_plan' => User::SUBSCRIPTION_ACTIVE,
            'subscription_status' => 'active',
        ]);

        $this->actingAs($user)->get(route('furimadeck-dashboard'))
            ->assertOk()
            ->assertSee(route('furimadeck-billing.index'), false)
            ->assertDontSee(route('furimadeck-accounting.index'), false);
        $this->actingAs($user)->get(route('furimadeck-account.edit'))
            ->assertOk()
            ->assertSee(route('furimadeck-billing.index'), false);
    }

    public function test_verified_user_can_view_their_dashboard_summary(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $marketplace = Marketplace::query()->create([
            'code' => 'dashboard-marketplace',
            'name' => 'ダッシュボード販売先',
            'base_url' => 'https://example.test',
            'fee_type' => 'percentage',
            'default_fee_rate' => 0,
            'is_active' => true,
        ]);
        $product = $user->products()->create([
            'internal_sku' => 'DASHBOARD-001',
            'product_name' => 'ダッシュボード商品',
            'condition' => 'used',
            'purchase_unit_cost' => 1000,
            'purchase_quantity' => 4,
            'quantity_available' => 4,
            'inventory_status' => 'in_stock',
        ]);
        $user->sales()->create([
            'product_id' => $product->id,
            'marketplace_id' => $marketplace->id,
            'internal_sku_snapshot' => $product->internal_sku,
            'product_name_snapshot' => $product->product_name,
            'quantity' => 1,
            'sold_price' => self::SALE_PRICE,
            'sold_at' => now(),
            'status' => 'completed',
            'cost_basis' => 1000,
            'net_profit' => self::SALE_PROFIT,
        ]);

        $this->actingAs($user)
            ->get(route('furimadeck-dashboard'))
            ->assertOk()
            ->assertSee('累計売上')
            ->assertSee('累計利益')
            ->assertSee('¥12,000')
            ->assertSee('¥4,200')
            ->assertSee('4点')
            ->assertSee('原価 ¥4,000')
            ->assertSee('FurimaDeckからのお知らせ')
            ->assertSee('経営インサイト')
            ->assertSee('利益サマリー')
            ->assertSee('データ保護とバックアップ')
            ->assertSee('の利益')
            ->assertDontSee('DAILY SALES')
            ->assertSee('furimadeckMonthlySalesChart', false)
            ->assertSee('aria-label="前の月を表示"', false)
            ->assertSee('aria-label="次の月を表示"', false);
    }

    public function test_navigation_exposes_sidebar_and_mobile_menu_controls(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)
            ->get(route('furimadeck-dashboard'))
            ->assertOk()
            ->assertSee('fd-navigation', false)
            ->assertSee('fd-nav-content', false)
            ->assertSee('aria-controls="fd-nav-content"', false)
            ->assertSee('@click="open = ! open"', false)
            ->assertSee('@keydown.escape="open = false"', false)
            ->assertSee('商品管理')
            ->assertSee('商品一覧')
            ->assertSee('仕入先')
            ->assertSee('売上分析')
            ->assertSee('アカウント');
    }

    public function test_beta_seller_can_filter_stagnant_inventory_without_changing_other_actions(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)
            ->get(route('furimadeck-improvement.index', ['stagnant_days' => 45]))
            ->assertOk()
            ->assertSee('滞留在庫の経過日数')
            ->assertSee('value="45"', false)
            ->assertSee('価格見直しの参考');

        $this->actingAs($user)
            ->getJson(route('furimadeck-improvement.index', ['stagnant_days' => 0]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stagnant_days');
    }
}
