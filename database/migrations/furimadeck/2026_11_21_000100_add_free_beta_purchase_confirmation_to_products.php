<?php

use App\Support\FurimaDeckMigrationSchemaGuard as Guard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Guard::ensureColumn('products', 'purchase_info_confirmed', ['tinyint', 'boolean', 'integer'], false, static function (Blueprint $table): void {
            $table->boolean('purchase_info_confirmed')->default(false);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('仕入確認の履歴を保護するため、列は削除しません。');
    }
};
