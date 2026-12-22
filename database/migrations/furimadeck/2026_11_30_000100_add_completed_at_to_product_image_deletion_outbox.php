<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'product_image_deletion_outbox';

    private const INDEX = 'product_image_deletion_outbox_completed_id_index';

    public function up(): void
    {
        Schema::connection('furimadeck')->table(self::TABLE, function (Blueprint $table): void {
            $table->timestamp('completed_at')->nullable()->after('last_attempted_at');
            $table->index(['completed_at', 'id'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (Schema::connection('furimadeck')->hasTable(self::TABLE)
            && Schema::connection('furimadeck')->hasColumn(self::TABLE, 'completed_at')
            && DB::connection('furimadeck')->table(self::TABLE)->whereNotNull('completed_at')->exists()) {
            throw new RuntimeException('Completed product image deletion records exist; preserve them before rolling back this migration.');
        }

        if (Schema::connection('furimadeck')->hasTable(self::TABLE)
            && Schema::connection('furimadeck')->hasColumn(self::TABLE, 'completed_at')) {
            Schema::connection('furimadeck')->table(self::TABLE, function (Blueprint $table): void {
                $table->dropIndex(self::INDEX);
                $table->dropColumn('completed_at');
            });
        }
    }
};
