<?php

namespace Tests\Feature;

use App\Models\Marketplace;
use App\Models\User;
use App\Services\FurimaDeckEntitlements;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FurimaDeckMariaDbCsvGateTest extends TestCase
{
    public function test_restore_csv_export_runs_against_mariadb_without_persisting_test_data(): void
    {
        if (env('FURIMADECK_MARIADB_GATE') !== '1') {
            $this->markTestSkipped('MariaDB gate is opt-in.');
        }

        config()->set('furimadeck.cutover_enabled', true);
        config()->set('furimadeck.product_management_enabled', true);
        DB::purge('furimadeck');
        DB::setDefaultConnection('furimadeck');
        $schema = Schema::connection('furimadeck');
        $this->assertTrue($schema->hasTable('products'));
        $this->assertTrue($schema->hasTable('listings'));
        $this->assertTrue($schema->hasTable('sales'));

        DB::beginTransaction();
        try {
            $marketplace = Marketplace::query()->create([
                'code' => 'mariadb-gate-'.bin2hex(random_bytes(4)),
                'name' => 'MariaDBゲート',
                'base_url' => 'https://example.test',
                'default_fee_rate' => 10,
                'is_active' => true,
            ]);
            $user = User::factory()->create([
                'email_verified_at' => now(),
                'subscription_plan' => User::SUBSCRIPTION_ACTIVE,
                'subscription_status' => 'active',
            ]);
            $product = $user->products()->create([
                'internal_sku' => 'MARIADB-GATE-001',
                'product_name' => 'MariaDB確認商品',
                'condition' => 'used',
                'purchase_unit_cost' => 1200,
                'purchase_quantity' => 1,
                'quantity_available' => 1,
                'inventory_status' => 'listed',
            ]);
            $user->listings()->create([
                'product_id' => $product->id,
                'marketplace_id' => $marketplace->id,
                'listing_title' => $product->product_name,
                'listing_price' => 2500,
                'expected_fee_rate' => 10,
                'shipping_fee' => 210,
                'status' => 'active',
            ]);

            $response = $this->actingAs($user)->get(route('furimadeck-export.restore-spec'));

            $response->assertOk()->assertDownload('furimadeck-restore.csv');
            $this->assertStringContainsString('MARIADB-GATE-001,MariaDB確認商品', $response->streamedContent());
        } finally {
            DB::rollBack();
        }
    }

    public function test_concurrent_beta_product_creation_respects_the_last_slot_on_mariadb(): void
    {
        if (env('FURIMADECK_MARIADB_GATE') !== '1') {
            $this->markTestSkipped('MariaDB gate is opt-in.');
        }

        $this->assertTrue(app()->environment('testing'));
        $connection = config('database.connections.furimadeck');
        $this->assertSame('mysql', $connection['driver']);
        $this->assertSame('127.0.0.1', $connection['host']);
        $this->assertSame('furimadeck_csv_gate', $connection['database']);
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('stream_socket_pair'));
        config(['furimadeck_beta.free_beta_enabled' => true]);
        DB::purge('furimadeck');
        DB::setDefaultConnection('furimadeck');
        $version = DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertStringContainsStringIgnoringCase('mariadb', $version);

        $owner = User::factory()->create(['email_verified_at' => now()]);
        $ownerId = $owner->id;
        $ownerEmail = $owner->email;
        try {
            $rows = [];
            for ($i = 1; $i <= 99; $i++) {
                $rows[] = [
                    'user_id' => $ownerId, 'internal_sku' => 'GATE-'.$i,
                    'product_name' => '検証商品'.$i, 'condition' => 'used',
                    'purchase_unit_cost' => 100, 'purchase_quantity' => 1,
                    'quantity_available' => 1, 'inventory_status' => 'in_stock',
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            DB::table('products')->insert($rows);
            DB::purge('furimadeck');
            $pairs = [];
            $children = [];
            for ($i = 0; $i < 2; $i++) {
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                $this->assertIsArray($pair);
                foreach ($pair as $socket) {
                    stream_set_timeout($socket, 20);
                }
                $pairs[] = $pair;
            }
            for ($i = 0; $i < 2; $i++) {
                $pid = pcntl_fork();
                $this->assertGreaterThanOrEqual(0, $pid);
                if ($pid === 0) {
                    $socket = $pairs[$i][1];
                    fwrite($socket, "ready\n");
                    if (trim((string) fgets($socket)) !== 'go') {
                        exit(1);
                    }
                    try {
                        DB::purge('furimadeck');
                        DB::transaction(function () use ($ownerId, $i): void {
                            $user = User::findOrFail($ownerId);
                            app(FurimaDeckEntitlements::class)->ensureBetaProductCapacity($user);
                            $user->products()->create([
                                'internal_sku' => 'GATE-RACE-'.$i, 'product_name' => '競合検証',
                                'condition' => 'used', 'purchase_unit_cost' => 100,
                                'purchase_quantity' => 1, 'quantity_available' => 1, 'inventory_status' => 'in_stock',
                            ]);
                        }, 3);
                        fwrite($socket, "created\n");
                    } catch (\RuntimeException $exception) {
                        fwrite($socket, str_contains($exception->getMessage(), '上限') ? "rejected\n" : "error\n");
                    } catch (\Throwable) {
                        fwrite($socket, "error\n");
                    }
                    fclose($socket);
                    exit(0);
                }
                $children[] = $pid;
            }
            foreach ($pairs as $pair) {
                $this->assertSame('ready', trim((string) fgets($pair[0])));
            }
            foreach ($pairs as $pair) {
                fwrite($pair[0], "go\n");
            }
            $results = [];
            foreach ($pairs as $pair) {
                $results[] = trim((string) fgets($pair[0]));
                fclose($pair[0]);
                fclose($pair[1]);
            }
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status));
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            sort($results);
            $this->assertSame(['created', 'rejected'], $results);
            $this->assertSame(100, User::findOrFail($ownerId)->products()->count());
        } finally {
            DB::table('products')->where('user_id', $ownerId)->delete();
            DB::table('users')->where('id', $ownerId)->where('email', $ownerEmail)->delete();
            DB::purge('furimadeck');
        }
    }
}
