<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProductImageDeletionOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class FurimaDeckFreeBetaReleaseSafetyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config()->set('database.connections.furimadeck', $connection);
        DB::purge('furimadeck');
        DB::setDefaultConnection('furimadeck');
        $this->artisan('migrate', [
            '--database' => 'furimadeck',
            '--path' => 'database/migrations/furimadeck',
        ])->assertSuccessful();
        config()->set('furimadeck_beta.free_beta_enabled', true);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('sqlite');
        DB::purge('furimadeck');

        parent::tearDown();
    }

    public function test_beta_blocks_registration_without_deliverable_mail(): void
    {
        config()->set('mail.default', 'log');

        $this->get(route('register'))->assertStatus(503);
        $this->post(route('register'), [
            'name' => 'Synthetic',
            'email' => 'synthetic@example.test',
        ])->assertStatus(503);

        $this->assertDatabaseCount('users', 0, 'furimadeck');
    }

    public function test_beta_off_preserves_registration_and_existing_contract(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', false);
        config()->set('furimadeck.cutover_enabled', true);
        config()->set('furimadeck.product_management_enabled', true);
        config()->set('mail.default', 'log');
        $user = User::factory()->create([
            'subscription_plan' => User::SUBSCRIPTION_ACTIVE,
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_synthetic',
        ]);
        $this->assertTrue($user->hasActiveSubscription());

        $this->get(route('register'))->assertOk();
        $this->actingAs($user)->get(route('furimadeck-billing.index'))->assertOk();
        $this->assertSame('sub_synthetic', $user->fresh()->stripe_subscription_id);
        $this->assertTrue($user->fresh()->hasActiveSubscription());
    }

    public function test_failed_image_deletion_is_retained_and_can_be_retried(): void
    {
        $filesystem = app('filesystem');
        $disk = Storage::fake('local');
        $key = 'products/1/synthetic.webp';
        $disk->put($key, 'synthetic');
        $outbox = app(ProductImageDeletionOutbox::class);
        $ids = $outbox->enqueuePathsByDisk(['local' => [$key]], 1);

        try {
            Storage::shouldReceive('disk')->with('local')->once()
                ->andThrow(new RuntimeException('Synthetic storage failure'));
            $result = $outbox->process($ids);
        } finally {
            Storage::swap($filesystem);
        }

        $this->assertSame(1, $result['pending']);
        $this->assertDatabaseHas('product_image_deletion_outbox', [
            'id' => $ids[0],
            'attempts' => 1,
            'completed_at' => null,
            'last_error_class' => RuntimeException::class,
        ], 'furimadeck');
        $disk->assertExists($key);

        DB::connection('furimadeck')->table('product_image_deletion_outbox')
            ->where('id', $ids[0])->update(['last_attempted_at' => null]);
        $this->assertSame(0, $outbox->process($ids)['pending']);
        $disk->assertMissing($key);
        $this->assertNotNull(DB::connection('furimadeck')->table('product_image_deletion_outbox')
            ->where('id', $ids[0])->value('completed_at'));
    }
}
