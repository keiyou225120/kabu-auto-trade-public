<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 見張りの参考値（2026-11-25 検証担当の依頼・利用者 OK）：その月に外した銘柄と外さなかった銘柄の平均騰落率。合図や売買には使わない
        Schema::table('portfolio_decisions', function (Blueprint $table) {
            $table->json('kept_codes')->nullable(); // 外さなかった（並べた）銘柄すべて。上位 30 だけでなく
        });
        Schema::table('portfolio_months', function (Blueprint $table) {
            $table->decimal('cut_pct', 10, 4)->nullable();      // 前の月末に外した銘柄の平均騰落率（%）
            $table->unsignedInteger('cut_count')->nullable();
            $table->decimal('kept_pct', 10, 4)->nullable();     // 前の月末に外さなかった対象銘柄の平均騰落率（%）
            $table->unsignedInteger('kept_count')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('portfolio_months', fn (Blueprint $table) => $table->dropColumn(['cut_pct', 'cut_count', 'kept_pct', 'kept_count']));
        Schema::table('portfolio_decisions', fn (Blueprint $table) => $table->dropColumn('kept_codes'));
    }
};
