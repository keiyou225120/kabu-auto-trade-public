<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 持ち株の時価の合計（/positions の評価金額）。買付余力と足して「口座の目安」にする（2026-11-13 利用者の依頼）
        Schema::table('broker_snapshots', function (Blueprint $table) {
            $table->decimal('holdings_value', 16, 2)->nullable()->after('cash');
        });
    }

    public function down(): void
    {
        Schema::table('broker_snapshots', fn (Blueprint $table) => $table->dropColumn('holdings_value'));
    }
};
