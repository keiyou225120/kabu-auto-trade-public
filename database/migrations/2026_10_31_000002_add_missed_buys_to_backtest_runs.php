<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 成績の指標「枠がいっぱいで買えなかった件数」（docs/03 §4.1）。売買記録には残らないので、実行中に数えて保存する。
        // この列を足す前の結果は null（画面では「—」）
        Schema::table('backtest_runs', function (Blueprint $table) {
            $table->unsignedInteger('missed_buy_count')->nullable()->after('loss_count');  // 銘柄 × 日の件数
            $table->unsignedInteger('missed_buy_days')->nullable()->after('missed_buy_count'); // それが起きた日数
        });
    }

    public function down(): void
    {
        Schema::table('backtest_runs', function (Blueprint $table) {
            $table->dropColumn(['missed_buy_count', 'missed_buy_days']);
        });
    }
};
