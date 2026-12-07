<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 買い条件「高値を初めて更新してから○日以内」「出来高倍率」と、点数の元（docs/02 §3.2.2〜3.2.3、§3.4）。
        // 既存の条件は「使わない」（null）と「MA 上昇率 × 係数」にして、今までと同じ動きにする
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->json('buy_breakout')->nullable()->after('buy_crosses');   // {period, days}
            $table->json('buy_volume')->nullable()->after('buy_breakout');    // {period, min_ratio}（min_ratio は null 可）
            $table->string('score_source')->default('ma_rate')->after('buy_volume'); // ma_rate / volume_ratio
        });
    }

    public function down(): void
    {
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->dropColumn(['buy_breakout', 'buy_volume', 'score_source']);
        });
    }
};
