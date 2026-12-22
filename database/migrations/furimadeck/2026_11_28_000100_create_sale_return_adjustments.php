<?php

use App\Support\FurimaDeckMigrationSchemaGuard as Guard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('furimadeck');
        if (! $schema->hasTable('sale_return_adjustments')) {
            $schema->create('sale_return_adjustments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('sale_id')->unique()->constrained('sales')->cascadeOnDelete();
                $table->unsignedInteger('actual_return_shipping_fee')->nullable();
                $table->unsignedInteger('sales_fee_refund_amount')->nullable();
                $table->unsignedInteger('shipping_fee_refund_amount')->nullable();
                $table->unsignedInteger('other_expense_refund_amount')->nullable();
                $table->string('item_disposition')->nullable();
                $table->integer('profit_amount')->nullable();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamps();
                $table->index(['confirmed_at', 'created_at']);
            });

            return;
        }

        $this->assertIdentityColumn('sale_return_adjustments');
        Guard::ensureColumn('sale_return_adjustments', 'sale_id', ['bigint', 'integer'], false, static function (Blueprint $table): void {
            $table->foreignId('sale_id');
        }, unsigned: true);
        Guard::ensureColumn('sale_return_adjustments', 'actual_return_shipping_fee', ['int', 'integer'], true, static function (Blueprint $table): void {
            $table->unsignedInteger('actual_return_shipping_fee')->nullable();
        }, unsigned: true);
        Guard::ensureColumn('sale_return_adjustments', 'sales_fee_refund_amount', ['int', 'integer'], true, static function (Blueprint $table): void {
            $table->unsignedInteger('sales_fee_refund_amount')->nullable();
        }, unsigned: true);
        Guard::ensureColumn('sale_return_adjustments', 'shipping_fee_refund_amount', ['int', 'integer'], true, static function (Blueprint $table): void {
            $table->unsignedInteger('shipping_fee_refund_amount')->nullable();
        }, unsigned: true);
        Guard::ensureColumn('sale_return_adjustments', 'other_expense_refund_amount', ['int', 'integer'], true, static function (Blueprint $table): void {
            $table->unsignedInteger('other_expense_refund_amount')->nullable();
        }, unsigned: true);
        Guard::ensureColumn('sale_return_adjustments', 'item_disposition', ['varchar'], true, static function (Blueprint $table): void {
            $table->string('item_disposition')->nullable();
        }, 255);
        Guard::ensureColumn('sale_return_adjustments', 'profit_amount', ['int', 'integer'], true, static function (Blueprint $table): void {
            $table->integer('profit_amount')->nullable();
        });
        Guard::ensureColumn('sale_return_adjustments', 'confirmed_at', ['timestamp', 'datetime'], true, static function (Blueprint $table): void {
            $table->timestamp('confirmed_at')->nullable();
        });
        Guard::ensureColumn('sale_return_adjustments', 'created_at', ['timestamp', 'datetime'], true, static function (Blueprint $table): void {
            $table->timestamps();
        });
        Guard::ensureColumn('sale_return_adjustments', 'updated_at', ['timestamp', 'datetime'], true, static function (Blueprint $table): void {
            $table->timestamp('updated_at')->nullable();
        });
        Guard::ensureForeignKey('sale_return_adjustments', 'sale_id', 'sales', 'cascade', 'sale_return_adjustments_sale_id_foreign', static function (Blueprint $table): void {
            $table->foreign('sale_id', 'sale_return_adjustments_sale_id_foreign')->references('id')->on('sales')->cascadeOnDelete();
        });
        Guard::ensureIndex('sale_return_adjustments', ['sale_id'], 'sale_return_adjustments_sale_id_unique', true, static function (Blueprint $table): void {
            $table->unique('sale_id', 'sale_return_adjustments_sale_id_unique');
        });
        Guard::ensureIndex('sale_return_adjustments', ['confirmed_at', 'created_at'], 'sale_return_adjustments_confirmed_at_created_at_index', false, static function (Blueprint $table): void {
            $table->index(['confirmed_at', 'created_at'], 'sale_return_adjustments_confirmed_at_created_at_index');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('返品損益の履歴を保護するため、このmigrationのテーブルは削除しません。バックアップ復元で切り戻してください。');
    }

    private function assertIdentityColumn(string $table): void
    {
        $schema = Schema::connection('furimadeck');
        $metadata = $schema->getColumn($table, 'id');
        if ($metadata === [] || ! ($metadata['auto_increment'] ?? false) || ! $schema->hasIndex($table, 'primary', 'primary')) {
            throw new RuntimeException('Existing FurimaDeck table has an incompatible identity column: '.$table);
        }
    }
};