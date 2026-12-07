<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 結果一覧で利回り（累積損益 ÷ 使ったお金）を表示・並べ替えするため、完了時に保存する（2026-11-06）。
        // この列を足す前の結果は backtest:fill-return-rates で 1 回だけ埋める
        Schema::table('backtest_runs', function (Blueprint $table) {
            $table->decimal('capital_used', 20, 6)->nullable()->after('unrealized_pnl'); // 使ったお金（同時に持っていた買付額の最大）
            $table->decimal('return_rate', 20, 6)->nullable()->after('capital_used');   // 利回り（%）
        });
    }

    public function down(): void
    {
        Schema::table('backtest_runs', function (Blueprint $table) {
            $table->dropColumn(['capital_used', 'return_rate']);
        });
    }
};
