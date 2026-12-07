<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 買い条件「値動きの大きさ」（2026-11-08、docs/02 §3.2.4）：{period, min, max}。使わなければ null。
        // 買い MA の上昇率の上限（max_rate）は buy_mas の JSON の中に入るので、列は増やさない
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->json('buy_volatility')->nullable()->after('buy_volume');
        });
    }

    public function down(): void
    {
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->dropColumn('buy_volatility');
        });
    }
};
