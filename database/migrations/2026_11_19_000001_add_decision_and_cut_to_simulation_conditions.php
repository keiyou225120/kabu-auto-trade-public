<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 第4弾の候補をアプリで確かめる（2026-11-19、docs/02）。どれも既定は今までの動き
        // decision_frequency：判断の日（daily 毎日／month_end 月末だけ）
        // cut_factors・cut_pct：下位○%を外す物差し（high52・mom12_1・ret1m）と割合
        // price_filter：株価の範囲の当て方（after_adjusted 並べた後に調整後で／before_raw 並べる前に調整前で）
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->string('decision_frequency', 10)->default('daily')->after('score_order');
            $table->json('cut_factors')->nullable()->after('decision_frequency');
            $table->decimal('cut_pct', 5, 2)->nullable()->after('cut_factors');
            $table->string('price_filter', 16)->default('after_adjusted')->after('price_min');
        });
    }

    public function down(): void
    {
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->dropColumn(['decision_frequency', 'cut_factors', 'cut_pct', 'price_filter']);
        });
    }
};
