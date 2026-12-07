<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            // awaiting | ordered | in_transit | arrived — only meaningful when is_backorder = true
            $table->string('backorder_status', 24)->nullable()->after('is_backorder');
            $table->date('expected_at')->nullable()->after('backorder_status');
            $table->string('backorder_note')->nullable()->after('expected_at');
        });

        DB::table('order_items')->where('is_backorder', true)->whereNull('backorder_status')->update(['backorder_status' => 'awaiting']);
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['backorder_status', 'expected_at', 'backorder_note']);
        });
    }
};
