<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'delivery_type')) {
                $table->string('delivery_type', 20)->nullable()->after('channel');
            }

            if (!Schema::hasColumn('orders', 'logistics_status')) {
                $table->string('logistics_status', 30)->nullable()->after('status');
            }

            if (!Schema::hasColumn('orders', 'picked_by')) {
                $table->foreignId('picked_by')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('orders', 'delivered_by')) {
                $table->foreignId('delivered_by')
                    ->nullable()
                    ->after('picked_by')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('orders', 'delivery_proof_path')) {
                $table->string('delivery_proof_path', 255)
                    ->nullable()
                    ->after('cancellation_reason');
            }

            if (!Schema::hasColumn('orders', 'delivered_at')) {
                $table->timestamp('delivered_at')
                    ->nullable()
                    ->after('delivery_proof_path');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->index('logistics_status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['logistics_status']);

            if (Schema::hasColumn('orders', 'delivered_by')) {
                $table->dropConstrainedForeignId('delivered_by');
            }

            if (Schema::hasColumn('orders', 'picked_by')) {
                $table->dropConstrainedForeignId('picked_by');
            }

            $columnsToDrop = array_filter([
                Schema::hasColumn('orders', 'delivery_type') ? 'delivery_type' : null,
                Schema::hasColumn('orders', 'logistics_status') ? 'logistics_status' : null,
                Schema::hasColumn('orders', 'delivery_proof_path') ? 'delivery_proof_path' : null,
                Schema::hasColumn('orders', 'delivered_at') ? 'delivered_at' : null,
            ]);

            if (!empty($columnsToDrop)) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }
};