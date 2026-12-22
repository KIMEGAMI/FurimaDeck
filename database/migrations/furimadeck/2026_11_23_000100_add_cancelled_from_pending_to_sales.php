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

        if (! $schema->hasTable('sales')) {
            throw new RuntimeException('Required FurimaDeck table is missing: sales');
        }

        if (! $schema->hasColumn('sales', 'cancelled_from_pending')) {
            Guard::ensureColumn('sales', 'cancelled_from_pending', ['tinyint', 'boolean', 'integer'], true, static function (Blueprint $table): void {
                $table->boolean('cancelled_from_pending')->nullable();
            });

            return;
        }

        $column = $schema->getColumn('sales', 'cancelled_from_pending');
        Guard::assertColumn($schema, 'sales', 'cancelled_from_pending', ['tinyint', 'boolean', 'integer'], (bool) ($column['nullable'] ?? false));

        if ((bool) ($column['nullable'] ?? false)) {
            return;
        }

        $default = $column['default'] ?? null;
        $normalizedDefault = strtolower(trim((string) $default, " \t\n\r\0\x0B'\"()"));
        $defaultIsFalse = $default === false
            || $default === 0
            || $normalizedDefault === 'false'
            || (is_numeric($normalizedDefault) && (float) $normalizedDefault === 0.0);

        if (! $defaultIsFalse) {
            throw new RuntimeException('Existing FurimaDeck cancellation column has an incompatible default: sales.cancelled_from_pending');
        }

        if (! $schema->hasColumn('sales', 'status')) {
            throw new RuntimeException('Existing FurimaDeck cancellation column cannot be verified without sales.status.');
        }

        $ambiguousCancelledSales = DB::connection('furimadeck')
            ->table('sales')
            ->where('status', 'cancelled')
            ->where('cancelled_from_pending', false)
            ->exists();

        if ($ambiguousCancelledSales) {
            throw new RuntimeException('Existing FurimaDeck cancellation rows have ambiguous origin: sales.cancelled_from_pending');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('売上取消の状態情報を保護するため、このmigrationの列は削除しません。バックアップ復元で切り戻してください。');
    }
};
